<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Api;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\Policy\RecordPolicy;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\RoleAudience;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Api\Application\Mcp\McpSwitch;
use App\Module\Api\Application\OAuth\OAuthApps;
use App\Module\Metadata\Application\Command\CreateFieldCommand;
use App\Module\Metadata\Application\Command\CreateObjectCommand;
use App\Module\Metadata\Application\Handler\CreateFieldHandler;
use App\Module\Metadata\Application\Handler\CreateObjectHandler;
use App\Module\Portal\Application\PortalAccess;
use App\Module\Portal\Application\PortalObjects;
use App\Module\Portal\Contract\PortalIdentitiesInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Rule\Contract\RuleJson;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Tests\Support\CreatesPortalCustomers;
use App\Tests\Support\SignsIn;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * A portal's applications (phase 2 of docs/internal/portal-plan.md): registered for a portal
 * object, allowed by its people through their portal, acting for them through the API with their
 * portal roles and $MY_RECORD.<object>; a first-party one allowed at sign-in; never a member's,
 * nor another portal's; its tokens gone with the access.
 */
final class PortalOAuthTest extends WebTestCase
{
    use CreatesPortalCustomers;
    use SignsIn;

    private const string REDIRECT = 'https://shop.example/callback';
    private const string PORTAL_PASSWORD = 'a portal passphrase';
    private const string VERIFIER = 'verifierverifierverifierverifierverifierverifierverifierverifier';

    private KernelBrowser $client;
    private string $mario;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $limits = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $limits);
        $limits->clear();
        $container = self::getContainer();
        self::createCustomers($container);
        $container->get(CreateObjectHandler::class)(new CreateObjectCommand('order', 'Order', 'Orders'));
        $field = $container->get(CreateFieldHandler::class);
        $field(new CreateFieldCommand('order', 'code', 'text', 'Code'));
        $field(new CreateFieldCommand('order', 'customer', 'relation', 'Customer', settings: ['target' => 'customer']));
        $container->get(PermissionSynchronizer::class)->syncAll();
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_CUSTOMER', null, [], RoleAudience::Portal);
        $container->get(RecordPoliciesInterface::class)->save(new RecordPolicy('ROLE_CUSTOMER', 'order', RecordAction::Read, RuleJson::decodeString('{"field":"customer","op":"eq","value":{"var":"MY_RECORD.customer"}}')));
        $container->get(PortalObjects::class)->setDefaultRole('customer', 'ROLE_CUSTOMER');

        $records = $container->get(RecordManagerInterface::class);
        $this->mario = self::createCustomer($container, 'Mario Rossi', 'mario@example.com');
        $lucia = self::createCustomer($container, 'Lucia Bianchi', 'lucia@example.com');
        $records->create(new RecordInput('order', ['code' => 'A-1', 'customer' => $this->mario]));
        $records->create(new RecordInput('order', ['code' => 'B-1', 'customer' => $lucia]));
        $this->activeIdentity($this->mario);
        $container->get(OAuthApps::class)->enable(true);
    }

    public function testAPortalUserAllowsTheirPortalsApplicationThroughTheirPortal(): void
    {
        $clientId = $this->registerApp(firstParty: false);

        // The workspace's authorization endpoint sends the request on to the portal's own page.
        $query = http_build_query($this->authorization($clientId, 'records:read model:write messages:write'));
        $this->client->request('GET', '/oauth/authorize?'.$query);
        self::assertStringStartsWith('/portal/customer/oauth/authorize?', (string) $this->client->getResponse()->headers->get('Location'));
        $this->client->followRedirect();
        self::assertResponseRedirects('/portal/customer/login');

        // Signed in, back to the request, then the consent page in the portal's look.
        $this->signInToThePortal();
        self::assertStringContainsString('/portal/customer/oauth/authorize?', (string) $this->client->getResponse()->headers->get('Location'));
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'Allow Shop?');
        self::assertSelectorTextContains('.md-login__card', 'mario@example.com');
        $this->client->submit($crawler->selectButton('Allow')->form());
        $token = $this->exchange($clientId);

        $me = $this->api($token, '/api/v1/me');
        self::assertIsArray($me['portal']);
        self::assertSame('customer', $me['portal']['object']);
        self::assertIsArray($me['portal']['record']);
        self::assertSame($this->mario, $me['portal']['record']['id']);
        self::assertNull($me['member']);
        self::assertIsArray($me['app']);
        self::assertSame(['records:read'], $me['app']['scopes'], 'A portal application never changes the model, nor opens the members\' messages.');
        $this->api($token, '/api/v1/conversations');
        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->client->getResponse()->headers->has('WWW-Authenticate'), 'No scope to ask for.');

        // Their orders only: the portal role's condition names $MY_RECORD.customer.
        $orders = json_encode($this->api($token, '/api/v1/objects/order/records'), \JSON_THROW_ON_ERROR);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('A-1', $orders);
        self::assertStringNotContainsString('B-1', $orders);

        self::getContainer()->get(McpSwitch::class)->enable(true);
        $this->client->request('POST', '/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json'], content: '{"jsonrpc":"2.0","id":1,"method":"ping"}');
        self::assertResponseStatusCodeSame(403);

        // Their portal lists it, and takes it back.
        $crawler = $this->client->request('GET', '/portal/customer/applications');
        self::assertSelectorTextContains('[data-allowed-app]', 'Shop');
        $this->client->submit($crawler->selectButton('Take back')->form());
        $this->api($token, '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testTheWorkspacesOwnApplicationIsAllowedAtSignIn(): void
    {
        $clientId = $this->registerApp(firstParty: true);
        $this->signInToThePortal();

        $this->client->request('GET', '/portal/customer/oauth/authorize?'.http_build_query($this->authorization($clientId)));
        $token = $this->exchange($clientId);
        $this->api($token, '/api/v1/me');
        self::assertResponseIsSuccessful();
    }

    public function testDeactivatingTheAccessRevokesItsTokens(): void
    {
        $clientId = $this->registerApp(firstParty: true);
        $this->signInToThePortal();
        $this->client->request('GET', '/portal/customer/oauth/authorize?'.http_build_query($this->authorization($clientId)));
        $token = $this->exchange($clientId);

        $access = self::getContainer()->get(PortalAccess::class);
        $identity = $access->ofRecord('customer', $this->mario);
        self::assertNotNull($identity);
        $access->deactivate($identity);

        self::assertSame([], self::getContainer()->get(OAuthApps::class)->allowedBy($identity->rbacId()));
        $this->api($token, '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testAMemberNeverAllowsAPortalsApplicationNorAnotherPortalsPeople(): void
    {
        $clientId = $this->registerApp(firstParty: true);
        $query = http_build_query($this->authorization($clientId));

        // A member signed in to the back office is no one on the portal.
        self::signIn($this->client, 'ada@example.com', [Permissions::SUPER_ADMIN_ROLE, Permissions::API_TOKENS]);
        $this->client->request('GET', '/portal/customer/oauth/authorize?'.$query);
        self::assertResponseRedirects('/portal/customer/login');

        // An employee, signed in to their own portal, can't allow the customers' application there.
        self::createEmployees(self::getContainer());
        $nina = self::createEmployee(self::getContainer(), 'nina@example.com');
        $this->activeIdentity($nina, 'employee');
        $this->signInToThePortal('nina@example.com', 'employee');
        $this->client->request('GET', '/portal/employee/oauth/authorize?'.$query);
        self::assertResponseStatusCodeSame(400);
    }

    public function testAnApplicationKeptToSomePortalRoles(): void
    {
        $roles = self::getContainer()->get(WorkspaceRolesInterface::class);
        $roles->createRole('ROLE_VIP', 'VIP', [], RoleAudience::Portal);
        $clientId = $this->registerApp(firstParty: true, portalRoles: ['ROLE_VIP']);
        $identifier = 'portal:'.$this->identityId();

        // Mario holds the customers' role only: refused.
        $this->signInToThePortal();
        $this->client->request('GET', '/portal/customer/oauth/authorize?'.http_build_query($this->authorization($clientId)));
        self::assertResponseStatusCodeSame(403);

        // Given the role, allowed.
        self::getContainer()->get(WorkspaceRolesInterface::class)->setRoles($identifier, ['ROLE_CUSTOMER', 'ROLE_VIP']);
        $this->client->request('GET', '/portal/customer/oauth/authorize?'.http_build_query($this->authorization($clientId)));
        $token = $this->exchange($clientId);
        $this->api($token, '/api/v1/me');
        self::assertResponseIsSuccessful();

        // The role renamed: the application follows it.
        self::getContainer()->get(WorkspaceRolesInterface::class)->renameRole('ROLE_VIP', 'ROLE_GOLD');
        self::assertSame(['ROLE_GOLD'], self::getContainer()->get(OAuthApps::class)->known($clientId)?->portalRoles);
        $this->api($token, '/api/v1/me');
        self::assertResponseIsSuccessful();

        // The role taken back: its token stops at once.
        self::getContainer()->get(WorkspaceRolesInterface::class)->setRoles($identifier, ['ROLE_CUSTOMER']);
        $this->api($token, '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testAPortalAdminChoosesWhoUsesTheApplication(): void
    {
        $container = self::getContainer();
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_VIP', 'VIP', [], RoleAudience::Portal);
        self::signIn($this->client, 'paula@example.com', [Permissions::API, Permissions::PORTAL]);
        $crawler = $this->client->request('GET', '/admin/api-apps');
        $form = $crawler->selectButton('Register')->form();
        $form['api_app[name]'] = 'Shop';
        $form['api_app[redirect_uris]'] = self::REDIRECT;
        $form['api_app[portal_object]'] = 'customer';
        foreach (self::boxes($form, 'api_app[portal_roles]') as $box) {
            if (['ROLE_VIP'] === $box->availableOptionValues()) {
                $box->tick();
            }
        }
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/api-apps');

        $apps = self::getContainer()->get(OAuthApps::class)->clients();
        self::assertSame(['ROLE_VIP'], $apps[0]->portalRoles);

        $id = $apps[0]->id;
        $name = 'api_app_roles_'.str_replace('-', '', $id);

        // No box ticked is no way to open it to everyone: refused, the roles kept.
        $crawler = $this->client->request('GET', '/admin/api-apps');
        self::assertSelectorTextContains('[data-api-app="'.$id.'"]', 'Only for: ROLE_VIP');
        $roles = $crawler->filter('[data-api-app="'.$id.'"]')->selectButton('Save the roles')->form();
        foreach (self::boxes($roles, $name.'[portal_roles]') as $box) {
            $box->untick();
        }
        $this->client->submit($roles);
        self::assertSame(['ROLE_VIP'], self::getContainer()->get(OAuthApps::class)->find($id)?->portalRoles);

        // A role deleted since stays, whatever is saved: it matches no one.
        $container = self::getContainer();
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_GOLD', 'VIP', [], RoleAudience::Portal);
        $container->get(OAuthApps::class)->keepToRoles($id, ['ROLE_VIP', 'ROLE_GOLD']);
        $container->get(WorkspaceRolesInterface::class)->deleteRole('ROLE_VIP');
        $crawler = $this->client->request('GET', '/admin/api-apps');
        self::assertSelectorTextContains('[data-api-app="'.$id.'"]', 'Roles deleted since, held by no one: ROLE_VIP');
        // Two roles of the same description, one box each.
        self::assertSelectorTextContains('[data-api-app="'.$id.'"]', 'VIP (ROLE_GOLD)');
        $roles = $crawler->filter('[data-api-app="'.$id.'"]')->selectButton('Save the roles')->form();
        foreach (self::boxes($roles, $name.'[portal_roles]') as $box) {
            $box->untick();
        }
        $this->client->submit($roles);
        self::assertSame(['ROLE_VIP'], self::getContainer()->get(OAuthApps::class)->find($id)?->portalRoles);

        // Said so: every person of the portal.
        $crawler = $this->client->request('GET', '/admin/api-apps');
        $roles = $crawler->filter('[data-api-app="'.$id.'"]')->selectButton('Save the roles')->form();
        foreach (self::boxes($roles, $name.'[everyone]') as $box) {
            $box->tick();
        }
        $this->client->submit($roles);
        self::assertResponseRedirects('/admin/api-apps');
        self::assertSame([], self::getContainer()->get(OAuthApps::class)->find($id)?->portalRoles);
    }

    public function testOnlyASuperAdminChangesWhoUsesTheWorkspacesOwnApplication(): void
    {
        $container = self::getContainer();
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_VIP', 'VIP', [], RoleAudience::Portal);
        $clientId = $this->registerApp(firstParty: true, portalRoles: ['ROLE_VIP']);
        $id = self::getContainer()->get(OAuthApps::class)->known($clientId)?->id;
        self::assertIsString($id);

        self::signIn($this->client, 'paula@example.com', [Permissions::API, Permissions::PORTAL]);
        $this->client->request('GET', '/admin/api-apps');
        self::assertSelectorNotExists('[data-api-app="'.$id.'"] details');
        $this->expectException(\InvalidArgumentException::class);
        self::getContainer()->get(OAuthApps::class)->keepToRoles($id, [], true);
    }

    public function testOnlyAPortalAdminRegistersAPortalsApplication(): void
    {
        $apps = self::getContainer()->get(OAuthApps::class);
        try {
            $apps->register('Tool', [self::REDIRECT], false, 'ada@example.com', null, true);
            self::fail('A members\' application is never first-party.');
        } catch (\InvalidArgumentException) {
        }
        try {
            $apps->register('Shop', [self::REDIRECT], false, 'ada@example.com', 'order');
            self::fail('Not a portal object.');
        } catch (\InvalidArgumentException) {
        }

        self::signIn($this->client, 'api.admin@example.com', [Permissions::API]);
        $crawler = $this->client->request('GET', '/admin/api-apps');
        self::assertCount(1, $crawler->filter('select[name="api_app[portal_object]"][disabled]'));

        // The workspace's own application, allowed without its people seeing it: super admins only.
        self::signIn($this->client, 'portal.admin@example.com', [Permissions::API, Permissions::PORTAL]);
        $crawler = $this->client->request('GET', '/admin/api-apps');
        self::assertCount(1, $crawler->filter('input[name="api_app[first_party]"][disabled]'));
        $this->client->submitForm('Register', [
            'api_app[name]' => 'Shop',
            'api_app[redirect_uris]' => self::REDIRECT,
            'api_app[portal_object]' => 'customer',
        ]);
        self::assertResponseRedirects('/admin/api-apps', 303);
        $registered = array_values(array_filter($apps->clients(), static fn ($client): bool => 'Shop' === $client->name));
        self::assertCount(1, $registered);
        self::assertSame('customer', $registered[0]->portalObject);
        self::assertFalse($registered[0]->firstParty);
        try {
            $apps->register('Own shop', [self::REDIRECT], false, 'portal.admin@example.com', 'customer', true);
            self::fail('No one signed in may grant the super admin role.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('super admin', $e->getMessage());
        }

        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/admin/api-apps');
        $this->client->submitForm('Register', [
            'api_app[name]' => 'Own shop',
            'api_app[redirect_uris]' => self::REDIRECT,
            'api_app[portal_object]' => 'customer',
            'api_app[first_party]' => true,
        ]);
        self::assertResponseRedirects('/admin/api-apps', 303);
        $own = array_values(array_filter($apps->clients(), static fn ($client): bool => 'Own shop' === $client->name));
        self::assertCount(1, $own);
        self::assertTrue($own[0]->firstParty);
    }

    public function testANewPasswordRevokesWhatTheOldOneAllowed(): void
    {
        $clientId = $this->registerApp(firstParty: false);
        $this->signInToThePortal();
        $crawler = $this->client->request('GET', '/portal/customer/oauth/authorize?'.http_build_query($this->authorization($clientId)));
        $this->client->submit($crawler->selectButton('Allow')->form());
        $token = $this->exchange($clientId);

        $access = self::getContainer()->get(PortalAccess::class);
        $identity = $access->ofRecord('customer', $this->mario);
        self::assertNotNull($identity);
        $access->setPassword($identity, 'a password the admin gave');

        $this->api($token, '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
    }

    /**
     * Registered as a super admin would (the only one who may mark it as the workspace's own).
     */
    public function testTheIdTokenNamesThePortalUserByTheirRecord(): void
    {
        $clientId = $this->registerApp(firstParty: true);
        $this->signInToThePortal();

        $this->client->request('GET', '/portal/customer/oauth/authorize?'.http_build_query($this->authorization($clientId, 'openid profile email') + ['nonce' => 'portal-nonce']));
        $tokens = $this->exchangeForTokens($clientId);
        self::assertIsString($tokens['id_token'] ?? null);
        $claims = json_decode((string) base64_decode(strtr(explode('.', $tokens['id_token'])[1], '-_', '+/'), true), true);
        self::assertIsArray($claims);
        $identity = self::getContainer()->get(PortalIdentitiesInterface::class)->active('portal:'.$this->identityId());
        self::assertNotNull($identity);
        self::assertSame($identity->id, $claims['sub']);
        self::assertSame(['Mario Rossi', 'mario@example.com', true, 'portal-nonce'], [$claims['name'], $claims['email'], $claims['email_verified'], $claims['nonce']]);
        self::assertIsInt($claims['auth_time']);
        self::assertArrayNotHasKey('given_name', $claims);
        self::assertIsString($tokens['access_token'] ?? null);

        $this->client->request('GET', '/oauth/userinfo', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$tokens['access_token']]);
        self::assertResponseIsSuccessful();
        self::assertSame(['sub' => $identity->id, 'name' => 'Mario Rossi', 'email' => 'mario@example.com', 'email_verified' => true], $this->decoded());
    }

    public function testThePortalsApplicationSignsItsPortalUserOut(): void
    {
        $clientId = $this->registerApp(firstParty: true);
        $this->signInToThePortal();
        $this->client->request('GET', '/portal/customer/oauth/authorize?'.http_build_query($this->authorization($clientId, 'openid')));
        $idToken = $this->exchangeForTokens($clientId)['id_token'] ?? null;
        self::assertIsString($idToken);

        // The workspace's sign-out endpoint sends it on to the portal's.
        $query = http_build_query(['id_token_hint' => $idToken, 'post_logout_redirect_uri' => self::REDIRECT, 'state' => 'bye']);
        $this->client->request('GET', '/oauth/logout?'.$query);
        self::assertResponseRedirects('/portal/customer/oauth/logout?'.$query, 307);
        $this->client->followRedirect();
        self::assertResponseRedirects(self::REDIRECT.'?state=bye', 303);
        $this->client->request('GET', '/portal/customer');
        self::assertResponseRedirects('/portal/customer/login');
        // Another portal's sign-out is not this application's.
        $this->client->request('GET', '/portal/supplier/oauth/logout?'.$query);
        self::assertResponseStatusCodeSame(400);
    }

    public function testThePortalsFrontendCallsTheApiFromItsOrigin(): void
    {
        $clientId = $this->registerApp(firstParty: true);
        // A members' application registering itself opens no origin.
        $this->client->request('POST', '/oauth/register', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['client_name' => 'Elsewhere', 'redirect_uris' => ['https://elsewhere.example/callback'], 'token_endpoint_auth_method' => 'none'], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);

        $preflight = ['HTTP_ORIGIN' => 'https://shop.example', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET', 'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization'];
        $this->client->request('OPTIONS', '/api/v1/me', server: $preflight);
        self::assertResponseStatusCodeSame(204);
        $headers = $this->client->getResponse()->headers;
        self::assertSame('https://shop.example', $headers->get('Access-Control-Allow-Origin'));
        self::assertStringContainsString('Authorization', (string) $headers->get('Access-Control-Allow-Headers'));
        self::assertStringContainsString('PATCH', (string) $headers->get('Access-Control-Allow-Methods'));
        self::assertNull($headers->get('Access-Control-Allow-Credentials'));

        foreach (['https://elsewhere.example', 'https://evil.example', 'http://shop.example'] as $origin) {
            $this->client->request('OPTIONS', '/api/v1/me', server: ['HTTP_ORIGIN' => $origin] + $preflight);
            self::assertResponseStatusCodeSame(204);
            self::assertNull($this->client->getResponse()->headers->get('Access-Control-Allow-Origin'), $origin);
        }

        // The token endpoint, then the API, from the frontend's origin.
        $this->signInToThePortal();
        $this->client->request('GET', '/portal/customer/oauth/authorize?'.http_build_query($this->authorization($clientId)));
        self::assertResponseStatusCodeSame(302);
        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $query);
        self::assertIsString($query['code'] ?? null);
        $this->client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $query['code'], 'redirect_uri' => self::REDIRECT, 'client_id' => $clientId, 'code_verifier' => self::VERIFIER], server: ['HTTP_ORIGIN' => 'https://shop.example']);
        self::assertResponseIsSuccessful();
        self::assertSame('https://shop.example', $this->client->getResponse()->headers->get('Access-Control-Allow-Origin'));
        $token = $this->decoded()['access_token'] ?? null;
        self::assertIsString($token);

        $this->client->request('GET', '/api/v1/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_ORIGIN' => 'https://shop.example']);
        self::assertResponseIsSuccessful();
        $headers = $this->client->getResponse()->headers;
        self::assertSame('https://shop.example', $headers->get('Access-Control-Allow-Origin'));
        self::assertStringContainsString('RateLimit-Remaining', (string) $headers->get('Access-Control-Expose-Headers'));
        self::assertContains('Origin', $this->client->getResponse()->getVary());

        // The applications turned off: no origin any more.
        self::getContainer()->get(OAuthApps::class)->enable(false);
        $this->client->request('OPTIONS', '/api/v1/me', server: $preflight);
        self::assertNull($this->client->getResponse()->headers->get('Access-Control-Allow-Origin'));
    }

    /**
     * The checkboxes of a multiple choice.
     *
     * @return list<ChoiceFormField>
     */
    private static function boxes(Form $form, string $name): array
    {
        $fields = $form[$name];
        $boxes = [];
        foreach (\is_array($fields) ? $fields : [$fields] as $field) {
            if ($field instanceof ChoiceFormField) {
                $boxes[] = $field;
            }
        }

        return $boxes;
    }

    private function identityId(): string
    {
        $id = self::getContainer()->get('doctrine.dbal.default_connection')->fetchOne('SELECT id FROM portal_identity WHERE record_id = ?', [$this->mario]);
        self::assertIsString($id);

        return $id;
    }

    /**
     * The redirect back to the application, its code exchanged: every token.
     *
     * @return array<string, mixed>
     */
    private function exchangeForTokens(string $clientId): array
    {
        self::assertResponseStatusCodeSame(302);
        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $query);
        self::assertIsString($query['code'] ?? null);
        $this->client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $query['code'], 'redirect_uri' => self::REDIRECT, 'client_id' => $clientId, 'code_verifier' => self::VERIFIER]);

        return $this->decoded();
    }

    /**
     * @param list<string> $portalRoles
     */
    private function registerApp(bool $firstParty, array $portalRoles = []): string
    {
        $container = self::getContainer();
        $container->get(UserManagerInterface::class)->createUser('owner@example.com', 'correct horse battery staple', 'Olivia', 'Owner');
        $container->get(RbacManagerInterface::class)->assign('owner@example.com', Permissions::SUPER_ADMIN_ROLE);
        $user = $container->get(UserProvider::class)->loadUserByIdentifier('owner@example.com');
        $tokens = $container->get(TokenStorageInterface::class);
        $tokens->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        try {
            return $container->get(OAuthApps::class)->register('Shop', [self::REDIRECT], false, 'owner@example.com', 'customer', $firstParty, $portalRoles)->client->clientId;
        } finally {
            $tokens->setToken(null);
        }
    }

    private function activeIdentity(string $recordId, string $object = 'customer'): void
    {
        $container = self::getContainer();
        $container->get('mailer.message_logger_listener')->reset();
        $container->get(PortalAccess::class)->give($object, $recordId);
        self::choosePortalPassword($container, self::getMailerMessage(), self::PORTAL_PASSWORD);
    }

    private function signInToThePortal(string $login = 'mario@example.com', string $object = 'customer'): void
    {
        $this->client->request('GET', '/portal/'.$object.'/login');
        $this->client->submitForm('Sign in', ['login' => $login, 'password' => self::PORTAL_PASSWORD]);
    }

    /**
     * @return array<string, string>
     */
    private function authorization(string $clientId, string $scope = 'records:read'): array
    {
        return [
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'scope' => $scope,
            'state' => 'state-1',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', self::VERIFIER, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];
    }

    /** The redirect back to the application, its code exchanged: the access token. */
    private function exchange(string $clientId): string
    {
        self::assertResponseStatusCodeSame(302);
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::REDIRECT.'?', $location);
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $query);
        self::assertIsString($query['code'] ?? null);
        $this->client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $query['code'], 'redirect_uri' => self::REDIRECT, 'client_id' => $clientId, 'code_verifier' => self::VERIFIER]);
        $tokens = $this->decoded();
        self::assertIsString($tokens['access_token'] ?? null, (string) $this->client->getResponse()->getContent());

        return $tokens['access_token'];
    }

    /**
     * @return array<string, mixed>
     */
    private function api(string $token, string $path): array
    {
        $this->client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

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
