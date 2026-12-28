<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Api;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Api\Application\ApiKeyManager;
use App\Module\Api\Application\Mcp\McpSwitch;
use App\Module\Api\Application\OAuth\OAuthApps;
use App\Module\Api\Domain\ApiKeyScope;
use App\Module\Api\Domain\OAuth\OAuthStorage;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\User\Application\Deletion\AccountDeletion;
use App\Module\User\Contract\UserManagerInterface;
use App\Tests\Support\CreatesWorkspaces;
use App\Tests\Support\FakePackageServer;
use App\Tests\Support\SignsIn;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Applications a member allows to act for them (OAuth 2, phase 0 of docs/internal/mcp-plan.md):
 * discovery, registration, the authorization code with PKCE, refresh, the API as the member,
 * revocation. As an MCP client such as claude.ai goes through it.
 *
 * Employees; the clerk role reads, creates and changes them.
 */
final class OAuthTest extends WebTestCase
{
    use CreatesWorkspaces;
    use SignsIn;

    private const string MEMBER = 'ada@example.com';

    private const string REDIRECT = 'https://app.example/callback';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        FakePackageServer::reset();
        // The requests counted by the tests before: not this test's.
        $limits = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $limits);
        $limits->clear();
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('employee', 'Employee', 'Employees');
        $metadata->createField('employee', 'name', 'text', 'Name', required: true);
        self::getContainer()->get(PermissionSynchronizer::class)->syncAll();
        self::getContainer()->get(WorkspaceRolesInterface::class)->createRole('ROLE_CLERK', 'Clerk', [
            Permissions::record('employee', RecordAction::Read),
            Permissions::record('employee', RecordAction::Create),
            Permissions::record('employee', RecordAction::Update),
        ]);
    }

    public function testOffUntilAnAdminTurnsThemOn(): void
    {
        foreach (['/.well-known/oauth-protected-resource/api', '/.well-known/oauth-authorization-server'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(404);
        }
        $this->client->request('POST', '/oauth/register', server: ['CONTENT_TYPE' => 'application/json'], content: '{"redirect_uris": ["https://app.example/callback"]}');
        self::assertResponseStatusCodeSame(404);
        // The API's challenge says nothing of them.
        $this->client->request('GET', '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
        self::assertSame('Bearer', $this->client->getResponse()->headers->get('WWW-Authenticate'));

        self::signIn($this->client, 'admin@example.com', [Permissions::API]);
        $crawler = $this->client->request('GET', '/admin/api-apps');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Turn applications on')->form());
        self::assertResponseRedirects('/admin/api-apps');
        self::assertStringContainsString('Applications are on', $this->client->followRedirect()->filter('#apps-switch')->text());
        self::assertTrue(self::getContainer()->get(OAuthApps::class)->enabled());
    }

    public function testDiscovery(): void
    {
        $this->enable();
        $this->client->request('GET', '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
        self::assertSame(
            'Bearer resource_metadata="http://localhost/.well-known/oauth-protected-resource/api", scope="records:read records:write model:write"',
            $this->client->getResponse()->headers->get('WWW-Authenticate'),
        );

        $resource = $this->get('/.well-known/oauth-protected-resource/api');
        self::assertSame('http://localhost/api', $resource['resource']);
        self::assertSame(['http://localhost'], $resource['authorization_servers']);
        // The messages are there to ask for, by name: the challenge above does not suggest them.
        self::assertSame(['records:read', 'records:write', 'model:write', 'messages:read', 'messages:write'], $resource['scopes_supported']);

        $server = $this->get('/.well-known/oauth-authorization-server');
        self::assertSame('http://localhost', $server['issuer']);
        self::assertSame('http://localhost/oauth/authorize', $server['authorization_endpoint']);
        self::assertSame('http://localhost/oauth/token', $server['token_endpoint']);
        self::assertSame('http://localhost/oauth/register', $server['registration_endpoint']);
        self::assertSame(['S256'], $server['code_challenge_methods_supported']);
        self::assertSame(['none', 'client_secret_basic', 'client_secret_post'], $server['token_endpoint_auth_methods_supported']);
        self::assertTrue($server['client_id_metadata_document_supported']);
        self::assertTrue($server['authorization_response_iss_parameter_supported']);
    }

    public function testTheWholeFlow(): void
    {
        $this->enable();
        $this->member();
        $clientId = $this->register();
        // Before any request: the container keeps the last request's user after it.
        $ada = self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('employee', ['name' => 'Ada']));

        $verifier = str_repeat('verifier', 8);
        $crawler = $this->client->request('GET', '/oauth/authorize?'.http_build_query($this->authorization($clientId, $verifier, 'records:read records:write') + ['resource' => 'http://localhost/api']));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Allow Test assistant?', $crawler->filter('h1')->text());
        self::assertStringContainsString('registered itself', $crawler->filter('.md-flash--warning')->text());
        self::assertStringContainsString('app.example', $crawler->filter('.md-login__card')->text());
        self::assertStringContainsString('Create, change and delete', $crawler->filter('ul')->text());
        self::assertSame('DENY', $this->client->getResponse()->headers->get('X-Frame-Options'));

        $this->client->submit($crawler->selectButton('Allow')->form());
        $back = $this->redirect();
        self::assertSame('state-1', $back['state']);
        self::assertSame('http://localhost', $back['iss']);

        // A wrong verifier gets nothing.
        $refused = $this->token(['grant_type' => 'authorization_code', 'code' => $back['code'], 'redirect_uri' => self::REDIRECT, 'client_id' => $clientId, 'code_verifier' => str_repeat('wrong', 10)]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid_grant', $refused['error']);

        $tokens = $this->token(['grant_type' => 'authorization_code', 'code' => $back['code'], 'redirect_uri' => self::REDIRECT, 'client_id' => $clientId, 'code_verifier' => $verifier]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertIsString($tokens['access_token']);
        self::assertIsString($tokens['refresh_token']);
        self::assertStringStartsWith('mdo_', $tokens['access_token']);
        self::assertSame('Bearer', $tokens['token_type']);
        // A code works once.
        $this->token(['grant_type' => 'authorization_code', 'code' => $back['code'], 'redirect_uri' => self::REDIRECT, 'client_id' => $clientId, 'code_verifier' => $verifier]);
        self::assertResponseStatusCodeSame(400);

        $me = $this->api('GET', $tokens['access_token'], '/api/v1/me');
        self::assertResponseIsSuccessful();
        self::assertSame(self::MEMBER, $me['member']);
        self::assertIsArray($me['app']);
        self::assertSame(['Test assistant', ['records:read', 'records:write']], [$me['app']['name'], $me['app']['scopes']]);

        // A write: the member its author, the application its path.
        $this->api('PATCH', $tokens['access_token'], '/api/v1/objects/employee/records/'.$ada->id, ['values' => ['name' => 'Ada Lovelace']]);
        self::assertResponseIsSuccessful();
        $history = $this->api('GET', $tokens['access_token'], '/api/v1/objects/employee/records/'.$ada->id.'/history');
        self::assertIsArray($history['data']);
        self::assertIsArray($history['data'][0]);
        self::assertSame([self::MEMBER, 'api_app', 'Test assistant'], [$history['data'][0]['actor'], $history['data'][0]['path'], $history['data'][0]['pathLabel']]);

        // Refreshed: new tokens, the old ones no more.
        $refreshed = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $clientId]);
        self::assertResponseIsSuccessful();
        self::assertIsString($refreshed['access_token']);
        self::assertIsString($refreshed['refresh_token']);
        self::assertNotSame($tokens['access_token'], $refreshed['access_token']);
        $this->api('GET', $tokens['access_token'], '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
        self::assertStringContainsString('error="invalid_token"', (string) $this->client->getResponse()->headers->get('WWW-Authenticate'));
        $again = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $clientId]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid_grant', $again['error']);
        $this->api('GET', $refreshed['access_token'], '/api/v1/me');
        self::assertResponseIsSuccessful();

        // Revoked by the application itself (RFC 7009): the refresh token and its access token.
        $this->client->request('POST', '/oauth/revoke', ['token' => $refreshed['refresh_token'], 'client_id' => $clientId]);
        self::assertResponseIsSuccessful();
        $this->api('GET', $refreshed['access_token'], '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
        $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $refreshed['refresh_token'], 'client_id' => $clientId]);
        self::assertResponseStatusCodeSame(400);
    }

    public function testDeniedTheApplicationGoesBackEmptyHanded(): void
    {
        $this->enable();
        $this->member();
        $clientId = $this->register();
        $crawler = $this->client->request('GET', '/oauth/authorize?'.http_build_query($this->authorization($clientId, str_repeat('verifier', 8))));
        $this->client->submit($crawler->selectButton('Don\'t allow')->form());
        $back = $this->redirect();
        self::assertSame(['access_denied', 'state-1', 'http://localhost'], [$back['error'], $back['state'], $back['iss']]);
        self::assertArrayNotHasKey('code', $back);
    }

    public function testPkceS256IsRequired(): void
    {
        $this->enable();
        $this->member();
        $clientId = $this->register();
        $query = $this->authorization($clientId, str_repeat('verifier', 8));

        $this->client->request('GET', '/oauth/authorize?'.http_build_query(['code_challenge_method' => 'plain'] + $query));
        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString('S256', (string) $this->client->getResponse()->getContent());
        unset($query['code_challenge'], $query['code_challenge_method']);
        $this->client->request('GET', '/oauth/authorize?'.http_build_query($query));
        self::assertResponseStatusCodeSame(400);
    }

    public function testTheRedirectUriMustBeTheApplications(): void
    {
        $this->enable();
        $this->member();
        $clientId = $this->register();
        $this->client->request('GET', '/oauth/authorize?'.http_build_query(['redirect_uri' => 'https://evil.example/callback'] + $this->authorization($clientId, str_repeat('verifier', 8))));
        // Shown here, never followed.
        self::assertResponseStatusCodeSame(400);
        self::assertFalse($this->client->getResponse()->headers->has('Location'));
    }

    public function testALoopbackRedirectOnAnyPort(): void
    {
        $this->enable();
        $this->member();
        $clientId = $this->register(['http://localhost:3118/callback']);
        $crawler = $this->client->request('GET', '/oauth/authorize?'.http_build_query(['redirect_uri' => 'http://localhost:54321/callback'] + $this->authorization($clientId, str_repeat('verifier', 8))));
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Allow')->form());
        self::assertStringStartsWith('http://localhost:54321/callback?code=', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testAResourceOfAnotherServerIsRefused(): void
    {
        $this->enable();
        $this->member();
        $clientId = $this->register();
        $this->client->request('GET', '/oauth/authorize?'.http_build_query(['resource' => 'https://other.example/mcp'] + $this->authorization($clientId, str_repeat('verifier', 8))));
        $back = $this->redirect();
        self::assertSame('invalid_target', $back['error']);
    }

    public function testAReadOnlyApplicationReadsOnly(): void
    {
        $this->enable();
        $this->member();
        $tokens = $this->allow($this->register(), 'records:read');

        $this->api('GET', $tokens['access_token'], '/api/v1/objects/employee/records');
        self::assertResponseIsSuccessful();
        // Encoded or not: the router takes both.
        foreach (['/api/v1', '/%61pi/v1'] as $api) {
            $this->api('POST', $tokens['access_token'], $api.'/objects/employee/records', ['values' => ['name' => 'Eve']]);
            self::assertResponseStatusCodeSame(403, $api);
            self::assertSame(
                'Bearer error="insufficient_scope", resource_metadata="http://localhost/.well-known/oauth-protected-resource/api", scope="records:write"',
                $this->client->getResponse()->headers->get('WWW-Authenticate'),
            );
        }
    }

    public function testTheMessagesAreScopesOfTheirOwn(): void
    {
        $this->enable();
        $this->member();
        self::getContainer()->get(RbacManagerInterface::class)->assign(self::MEMBER, Permissions::MESSAGES);
        $clientId = $this->register();

        // Given the records, not the messages.
        $token = $this->allow($clientId, 'records:write')['access_token'];
        $this->api('GET', $token, '/api/v1/conversations');
        self::assertResponseStatusCodeSame(403);
        self::assertStringEndsWith('scope="messages:read"', (string) $this->client->getResponse()->headers->get('WWW-Authenticate'));

        // Given the messages, not the records.
        $token = $this->allow($clientId, 'messages:read')['access_token'];
        $this->api('GET', $token, '/api/v1/conversations');
        self::assertResponseIsSuccessful();
        $this->api('POST', $token, '/api/v1/conversations', ['to' => [], 'body' => 'Hello']);
        self::assertResponseStatusCodeSame(403);
        self::assertStringEndsWith('scope="messages:write"', (string) $this->client->getResponse()->headers->get('WWW-Authenticate'));
        $me = $this->api('GET', $token, '/api/v1/me');
        self::assertResponseIsSuccessful();
        self::assertIsArray($me['app']);
        self::assertSame(['messages:read'], $me['app']['scopes']);
        foreach (['/api/v1/objects', '/api/v1/objects/employee', '/api/v1/objects/employee/records'] as $path) {
            $this->api('GET', $token, $path);
            self::assertResponseStatusCodeSame(403, $path);
            self::assertStringEndsWith('scope="records:read"', (string) $this->client->getResponse()->headers->get('WWW-Authenticate'));
        }
        $this->api('POST', $token, '/api/v1/objects/employee/records', ['values' => ['name' => 'Eve']]);
        self::assertResponseStatusCodeSame(403);
        self::getContainer()->get(McpSwitch::class)->enable(true);
        $this->api('POST', $token, '/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']);
        self::assertResponseStatusCodeSame(403);
        $document = $this->api('GET', $token, '/api/v1/openapi.json');
        self::assertIsArray($document['paths']);
        self::assertSame(['/me', '/openapi.json', '/conversations', '/conversations/members', '/conversations/{id}', '/conversations/{id}/messages'], array_keys($document['paths']));

        // Writing reads too.
        $token = $this->allow($clientId, 'messages:write')['access_token'];
        $this->api('GET', $token, '/api/v1/conversations');
        self::assertResponseIsSuccessful();
        $this->api('POST', $token, '/api/v1/conversations', ['to' => [], 'body' => 'Hello']);
        self::assertResponseStatusCodeSame(422);
    }

    /** Writing the records is not writing the messages, however the path is written. */
    public function testTheMessagesTakeTheirOwnScopeOnAnEncodedPathToo(): void
    {
        $this->enable();
        $this->member();
        self::getContainer()->get(RbacManagerInterface::class)->assign(self::MEMBER, Permissions::MESSAGES);
        $token = $this->allow($this->register(), 'records:read records:write messages:read')['access_token'];

        foreach (['/api/v1/conversations', '/api/v1/%63onversations', '/api/v1%2Fconversations'] as $path) {
            $this->api('GET', $token, $path);
            self::assertResponseIsSuccessful();
            $this->api('POST', $token, $path, ['to' => [], 'body' => 'Hello']);
            self::assertResponseStatusCodeSame(403, $path);
            self::assertStringEndsWith('scope="messages:write"', (string) $this->client->getResponse()->headers->get('WWW-Authenticate'));
        }
    }

    public function testOnlyAMemberWithTheApiPermissionAllows(): void
    {
        $this->enable();
        $clientId = $this->register();
        self::signIn($this->client, 'bob@example.com', ['ROLE_CLERK']);
        $this->client->request('GET', '/oauth/authorize?'.http_build_query($this->authorization($clientId, str_repeat('verifier', 8))));
        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString('permission to use the API', (string) $this->client->getResponse()->getContent());
    }

    public function testAnApplicationStopsWhenItsMemberMayNoLonger(): void
    {
        $this->enable();
        $this->member();
        $clientId = $this->register();
        $tokens = $this->allow($clientId, 'records:read');

        self::getContainer()->get(RbacManagerInterface::class)->revoke(self::MEMBER, Permissions::API_TOKENS);
        $problem = $this->api('GET', $tokens['access_token'], '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
        self::assertIsString($problem['detail']);
        self::assertStringContainsString('api.tokens', $problem['detail']);
        $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $clientId]);
        self::assertResponseStatusCodeSame(400);

        self::getContainer()->get(RbacManagerInterface::class)->assign(self::MEMBER, Permissions::API_TOKENS);
        $this->api('GET', $tokens['access_token'], '/api/v1/me');
        self::assertResponseIsSuccessful();
        self::getContainer()->get(UserManagerInterface::class)->deactivate(self::MEMBER);
        $this->api('GET', $tokens['access_token'], '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testTurnedOffTheTokensStop(): void
    {
        $this->enable();
        $this->member();
        $tokens = $this->allow($this->register(), 'records:read');
        self::getContainer()->get(OAuthApps::class)->enable(false);
        $this->api('GET', $tokens['access_token'], '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testTheMemberTakesThePermissionBack(): void
    {
        $this->enable();
        $this->member();
        $tokens = $this->allow($this->register(), 'records:read');

        $crawler = $this->client->request('GET', '/account/api-tokens');
        self::assertStringContainsString('Test assistant', $crawler->filter('#apps + p + .md-table-scroll')->text());
        $this->client->submit($crawler->filter('[data-allowed-app]')->selectButton('Revoke')->form());
        self::assertResponseRedirects('/account/api-tokens');
        self::assertStringContainsString('No application acts for you', $this->client->followRedirect()->text());
        $this->api('GET', $tokens['access_token'], '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testAnAdminRevokesTheApplication(): void
    {
        $this->enable();
        $this->member();
        $tokens = $this->allow($this->register(), 'records:read');

        self::signIn($this->client, 'admin@example.com', [Permissions::API]);
        $crawler = $this->client->request('GET', '/admin/api-apps');
        self::assertStringContainsString('Registered itself', $crawler->filter('tbody')->text());
        $this->client->submit($crawler->filter('tbody')->selectButton('Revoke')->form());
        self::assertResponseRedirects('/admin/api-apps');
        $this->api('GET', $tokens['access_token'], '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testTheFormSaysWhyOnlyTheMembersAreOffered(): void
    {
        // An admin of the API who doesn't manage the portal.
        self::signIn($this->client, 'api.admin@example.com', [Permissions::API]);
        $crawler = $this->client->request('GET', '/admin/api-apps');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('needs the admin.portal permission too', $crawler->filter('#api_app_portal_object_help')->text());

        // A super admin, in a workspace with no portal object: where to make one.
        self::signInAsSuperAdmin($this->client);
        $crawler = $this->client->request('GET', '/admin/api-apps');
        self::assertStringContainsString('no object is a portal object yet', $crawler->filter('#api_app_portal_object_help')->text());
        self::assertSame('/admin/objects/list', $crawler->filter('#api_app_portal_object_help a')->attr('href'));
    }

    public function testAnAdminRegistersAConfidentialApplication(): void
    {
        $this->enable();
        self::signIn($this->client, 'admin@example.com', [Permissions::API]);
        $crawler = $this->client->request('GET', '/admin/api-apps');
        $this->client->submit($crawler->selectButton('Register')->form(), [
            'api_app[name]' => 'Our assistant',
            'api_app[redirect_uris]' => self::REDIRECT."\nhttp://127.0.0.1:8080/cb",
            'api_app[confidential]' => '1',
        ]);
        self::assertResponseRedirects('/admin/api-apps');
        $crawler = $this->client->followRedirect();
        $clientId = $crawler->filter('[data-api-app-client-id]')->text();
        $secret = $crawler->filter('[data-api-app-secret]')->text();
        self::assertStringStartsWith('mdos_', $secret);

        $this->member();
        $verifier = str_repeat('verifier', 8);
        $crawler = $this->client->request('GET', '/oauth/authorize?'.http_build_query($this->authorization($clientId, $verifier)));
        self::assertCount(0, $crawler->filter('.md-flash--warning'));
        $this->client->submit($crawler->selectButton('Allow')->form());
        $code = $this->redirect()['code'];

        $without = $this->token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::REDIRECT, 'client_id' => $clientId, 'code_verifier' => $verifier]);
        self::assertSame('invalid_request', $without['error']);
        $this->client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::REDIRECT, 'code_verifier' => $verifier], server: ['PHP_AUTH_USER' => $clientId, 'PHP_AUTH_PW' => $secret]);
        self::assertResponseIsSuccessful();
    }

    public function testAnApplicationKnownByItsMetadataDocument(): void
    {
        $this->enable();
        $this->member();
        $clientId = 'https://assistant.example/oauth/client.json';
        FakePackageServer::serve($clientId, json_encode([
            'client_id' => $clientId,
            'client_name' => 'Document assistant',
            'redirect_uris' => [self::REDIRECT],
            'token_endpoint_auth_method' => 'none',
        ], \JSON_THROW_ON_ERROR));

        $verifier = str_repeat('verifier', 8);
        $crawler = $this->client->request('GET', '/oauth/authorize?'.http_build_query($this->authorization($clientId, $verifier)));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Allow Document assistant?', $crawler->filter('h1')->text());
        self::assertStringContainsString($clientId, $crawler->filter('.md-flash--warning')->text());
        $this->client->submit($crawler->selectButton('Allow')->form());
        $tokens = $this->token(['grant_type' => 'authorization_code', 'code' => $this->redirect()['code'], 'redirect_uri' => self::REDIRECT, 'client_id' => $clientId, 'code_verifier' => $verifier]);
        self::assertResponseIsSuccessful();
        self::assertIsString($tokens['access_token']);

        // Revoked, it stays revoked: collected, it would be known again by its document.
        $apps = self::getContainer()->get(OAuthApps::class);
        $id = $apps->clients()[0]->id;
        self::assertTrue($apps->revoke($id));
        $far = new \DateTimeImmutable('+1 year');
        self::getContainer()->get(OAuthStorage::class)->collect($far, $far);
        self::assertNotNull($apps->find($id));
        $this->client->request('GET', '/oauth/authorize?'.http_build_query($this->authorization($clientId, $verifier)));
        self::assertResponseStatusCodeSame(400);

        // A document naming another client_id is no document of this one.
        $other = 'https://assistant.example/oauth/other.json';
        FakePackageServer::serve($other, json_encode(['client_id' => 'https://elsewhere.example/c.json', 'redirect_uris' => [self::REDIRECT]], \JSON_THROW_ON_ERROR));
        $this->client->request('GET', '/oauth/authorize?'.http_build_query($this->authorization($other, $verifier)));
        self::assertResponseStatusCodeSame(400);
    }

    public function testATokenIsItsWorkspacesOnly(): void
    {
        $this->enable();
        $this->member();
        $tokens = $this->allow($this->register(), 'records:read');
        $container = self::getContainer();
        $acme = self::createWorkspace($container, 'acme', 'Acme');
        self::useWorkspace($container, $acme);
        $container->get(OAuthApps::class)->enable(true);

        $this->client->request('GET', '/api/v1/me', server: ['HTTP_HOST' => 'acme.localhost', 'HTTP_AUTHORIZATION' => 'Bearer '.$tokens['access_token']]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testRegistrationIsChecked(): void
    {
        $this->enable();
        $this->client->request('POST', '/oauth/register', server: ['CONTENT_TYPE' => 'application/json'], content: '{"redirect_uris": ["http://app.example/callback"]}');
        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString('invalid_redirect_uri', (string) $this->client->getResponse()->getContent());
        $this->client->request('POST', '/oauth/register', server: ['CONTENT_TYPE' => 'application/json'], content: '{"redirect_uris": ["https://app.example/callback"], "grant_types": ["client_credentials"]}');
        self::assertResponseStatusCodeSame(400);
        self::assertStringContainsString('invalid_client_metadata', (string) $this->client->getResponse()->getContent());
    }

    public function testTheExpiredAndTheUnusedAreCollected(): void
    {
        $this->enable();
        $this->register();
        $command = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('oauth:gc'));
        $command->execute([]);
        $command->assertCommandIsSuccessful();
        // Registered just now: kept.
        self::assertStringContainsString('0 unused application(s) deleted', $command->getDisplay());
        self::assertCount(1, self::getContainer()->get(OAuthApps::class)->clients());
    }

    public function testADeletedAccountsGrantsGo(): void
    {
        $this->enable();
        $this->member();
        $tokens = $this->allow($this->register(), 'records:read');
        self::getContainer()->get(AccountDeletion::class)->deleteByAdmin(self::MEMBER);
        self::assertSame([], self::getContainer()->get(OAuthApps::class)->allowedBy(self::MEMBER));
        $this->api('GET', $tokens['access_token'], '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testANewPasswordDeletesTheGrants(): void
    {
        $this->enable();
        $this->member();
        $tokens = $this->allow($this->register(), 'records:read');
        $users = self::getContainer()->get(UserManagerInterface::class);
        $users->changePassword(self::MEMBER, self::PASSWORD, 'a brand new passphrase');
        self::assertSame([], self::getContainer()->get(OAuthApps::class)->allowedBy(self::MEMBER));
        $this->api('GET', $tokens['access_token'], '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testAPasswordResetDeletesTheGrants(): void
    {
        $this->enable();
        $this->member();
        $tokens = $this->allow($this->register(), 'records:read');
        $users = self::getContainer()->get(UserManagerInterface::class);
        $reset = $users->requestPasswordReset(self::MEMBER);
        self::assertNotNull($reset);
        $users->resetPassword($reset->token, 'another brand new passphrase');
        $this->api('GET', $tokens['access_token'], '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testAPasswordResetRevokesThePersonalTokens(): void
    {
        $this->member();
        $keys = self::getContainer()->get(ApiKeyManager::class);
        $issued = $keys->createPersonal('Sync', self::MEMBER, ApiKeyScope::Read, 30);
        $users = self::getContainer()->get(UserManagerInterface::class);

        // Changed after the current password: the member was signed in, their tokens go on.
        $users->changePassword(self::MEMBER, self::PASSWORD, 'a brand new passphrase');
        $this->api('GET', $issued->token, '/api/v1/me');
        self::assertResponseIsSuccessful();

        // Reset through a link: whoever held the account may have made it.
        $reset = $users->requestPasswordReset(self::MEMBER);
        self::assertNotNull($reset);
        $users->resetPassword($reset->token, 'another brand new passphrase');
        $this->api('GET', $issued->token, '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
        self::assertTrue($keys->find($issued->key->id)?->isRevoked(), 'Still listed, revoked.');
    }

    private function enable(): void
    {
        self::getContainer()->get(OAuthApps::class)->enable(true);
    }

    private function member(): void
    {
        self::signIn($this->client, self::MEMBER, ['ROLE_CLERK', Permissions::API_TOKENS]);
    }

    /**
     * @param list<string> $redirectUris
     */
    private function register(array $redirectUris = [self::REDIRECT]): string
    {
        $this->client->request('POST', '/oauth/register', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'client_name' => 'Test assistant',
            'redirect_uris' => $redirectUris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_method' => 'none',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $registered = $this->decoded();
        self::assertIsString($registered['client_id']);
        self::assertArrayNotHasKey('client_secret', $registered);

        return $registered['client_id'];
    }

    /**
     * @return array<string, string>
     */
    private function authorization(string $clientId, string $verifier, string $scope = 'records:read'): array
    {
        return [
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'scope' => $scope,
            'state' => 'state-1',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];
    }

    /**
     * The member allows the application: its tokens.
     *
     * @return array{access_token: string, refresh_token: string}
     */
    private function allow(string $clientId, string $scope): array
    {
        $verifier = str_repeat('verifier', 8);
        $crawler = $this->client->request('GET', '/oauth/authorize?'.http_build_query($this->authorization($clientId, $verifier, $scope)));
        $this->client->submit($crawler->selectButton('Allow')->form());
        $tokens = $this->token(['grant_type' => 'authorization_code', 'code' => $this->redirect()['code'], 'redirect_uri' => self::REDIRECT, 'client_id' => $clientId, 'code_verifier' => $verifier]);
        self::assertIsString($tokens['access_token']);
        self::assertIsString($tokens['refresh_token']);

        return ['access_token' => $tokens['access_token'], 'refresh_token' => $tokens['refresh_token']];
    }

    /**
     * The query of the redirect back to the application.
     *
     * @return array<string, string>
     */
    private function redirect(): array
    {
        self::assertResponseStatusCodeSame(302);
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::REDIRECT.'?', $location);
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $query);
        $strings = [];
        foreach ($query as $name => $value) {
            $strings[(string) $name] = \is_string($value) ? $value : '';
        }

        return $strings;
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return array<string, mixed>
     */
    private function token(array $parameters): array
    {
        $this->client->request('POST', '/oauth/token', $parameters);

        return $this->decoded();
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $path): array
    {
        $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();

        return $this->decoded();
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function api(string $method, string $token, string $path, ?array $body = null): array
    {
        $this->client->request($method, $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json'], content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));

        return $this->decoded();
    }

    /**
     * @return array<string, mixed>
     */
    private function decoded(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);
        $members = [];
        foreach (\is_array($decoded) ? $decoded : [] as $name => $value) {
            $members[(string) $name] = $value;
        }

        return $members;
    }
}
