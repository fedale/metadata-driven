<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Api;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\FieldAction;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Api\Application\ApiKeyManager;
use App\Module\Api\Application\IssuedApiKey;
use App\Module\Api\Domain\ApiKeyScope;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\User\Application\Deletion\AccountDeletion;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Tests\Support\SignsIn;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Personal tokens (phase 4 of docs/internal/rest-api-plan.md): a member's own, made on their
 * account's page with api.tokens, calling the API as the member, within a scope, as long as they
 * may.
 *
 * Employees, their salary restricted for reading; the clerk role reads them (the salary too),
 * creates and changes them.
 */
final class ApiTokenTest extends WebTestCase
{
    use SignsIn;

    private const string MEMBER = 'ada@example.com';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('employee', 'Employee', 'Employees');
        $metadata->createField('employee', 'name', 'text', 'Name', required: true);
        $metadata->createField('employee', 'salary', 'number', 'Salary');
        $metadata->restrictField('employee', 'salary', FieldRestriction::Read);
        self::getContainer()->get(PermissionSynchronizer::class)->syncAll();
        self::getContainer()->get(WorkspaceRolesInterface::class)->createRole('ROLE_CLERK', 'Clerk', [
            Permissions::record('employee', RecordAction::Read),
            Permissions::record('employee', RecordAction::Create),
            Permissions::record('employee', RecordAction::Update),
            Permissions::field('employee', 'salary', FieldAction::Read),
        ]);
        // Not signed in: an API request never is.
        self::createUser(self::MEMBER);
        foreach (['ROLE_CLERK', Permissions::API_TOKENS] as $item) {
            self::getContainer()->get(RbacManagerInterface::class)->assign(self::MEMBER, $item);
        }
    }

    public function testThePage(): void
    {
        $this->client->loginUser(self::getContainer()->get(UserProvider::class)->loadUserByIdentifier(self::MEMBER));
        $crawler = $this->client->request('GET', '/account');
        self::assertCount(1, $crawler->filter('a[href="/account/api-tokens"]'));

        $this->client->request('GET', '/account/api-tokens');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Make the token', ['api_token[name]' => 'Monthly report', 'api_token[scope]' => 'read', 'api_token[expires]' => '30']);
        self::assertResponseRedirects('/account/api-tokens');
        $crawler = $this->client->followRedirect();
        $token = $crawler->filter('[data-api-token]')->text();
        self::assertMatchesRegularExpression('/^mdp_[0-9a-f]{12}_\S{43}$/', $token);
        self::assertStringContainsString('Monthly report', $crawler->filter('tbody')->text());
        self::assertStringContainsString('Read only', $crawler->filter('tbody')->text());
        // Shown once.
        $crawler = $this->client->request('GET', '/account/api-tokens');
        self::assertCount(0, $crawler->filter('[data-api-token]'));

        $this->call('GET', $token, '/api/v1/me');
        self::assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('tbody')->selectButton('Revoke')->form());
        self::assertResponseRedirects('/account/api-tokens');
        self::assertStringContainsString('Revoked', $this->client->followRedirect()->filter('tbody')->text());
        $this->call('GET', $token, '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testTheMessagesAreAChoiceOfWhoUsesThem(): void
    {
        $user = self::getContainer()->get(UserProvider::class)->loadUserByIdentifier(self::MEMBER);
        $this->client->loginUser($user);
        $crawler = $this->client->request('GET', '/account/api-tokens');
        self::assertCount(0, $crawler->filter('#api_token_messages'));

        self::getContainer()->get(RbacManagerInterface::class)->assign(self::MEMBER, Permissions::MESSAGES);
        $crawler = $this->client->request('GET', '/account/api-tokens');
        self::assertNull($crawler->filter('#api_token_messages')->attr('checked'), 'Never without choosing it.');
        $this->client->submitForm('Make the token', ['api_token[name]' => 'My chats', 'api_token[messages]' => true]);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Read only, messages too', $crawler->filter('tbody')->text());

        $token = $crawler->filter('[data-api-token]')->text();
        $me = $this->json('GET', $token, '/api/v1/me');
        self::assertIsArray($me['key']);
        self::assertTrue($me['key']['messages']);
        $this->json('GET', $token, '/api/v1/conversations');
        self::assertResponseIsSuccessful();
    }

    public function testThePageNeedsItsPermission(): void
    {
        self::signIn($this->client, 'bob@example.com', ['ROLE_CLERK']);
        $crawler = $this->client->request('GET', '/account');
        self::assertCount(0, $crawler->filter('a[href="/account/api-tokens"]'));
        $this->client->request('GET', '/account/api-tokens');
        self::assertResponseStatusCodeSame(403);

        $this->expectException(\InvalidArgumentException::class);
        self::getContainer()->get(ApiKeyManager::class)->createPersonal('Mine', 'bob@example.com', ApiKeyScope::Read, 30);
    }

    public function testNoOneRevokesAnothersToken(): void
    {
        $issued = $this->issue(ApiKeyScope::Read);
        self::signIn($this->client, 'bob@example.com', [Permissions::API_TOKENS]);
        $crawler = $this->client->request('GET', '/account/api-tokens');
        self::assertStringNotContainsString($issued->key->name, (string) $this->client->getResponse()->getContent());
        self::assertCount(0, $crawler->filter('tbody'));
        $this->client->request('POST', '/account/api-tokens/'.$issued->key->id.'/revoke');
        self::assertResponseStatusCodeSame(404);
        self::assertFalse(self::getContainer()->get(ApiKeyManager::class)->revokeOwn($issued->key->id, 'bob@example.com'));
    }

    public function testATokenActsAsItsMember(): void
    {
        $token = $this->issue(ApiKeyScope::Write)->token;
        // Before any request: the container keeps the last request's user after it.
        $ada = self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('employee', ['name' => 'Ada', 'salary' => 3000]));

        $me = $this->json('GET', $token, '/api/v1/me');
        self::assertSame(self::MEMBER, $me['member']);
        self::assertNull($me['role']);
        self::assertIsArray($me['key']);
        self::assertSame([true, 'write'], [$me['key']['personal'], $me['key']['scope']]);

        // The member's own rights: the salary they may read.
        $record = $this->json('GET', $token, '/api/v1/objects/employee/records/'.$ada->id);
        self::assertIsArray($record['values']);
        self::assertSame(3000, $record['values']['salary']);

        // A write: the member its author, the token its path.
        $this->json('PATCH', $token, '/api/v1/objects/employee/records/'.$ada->id, ['values' => ['name' => 'Ada Lovelace']]);
        self::assertResponseIsSuccessful();
        $history = $this->json('GET', $token, '/api/v1/objects/employee/records/'.$ada->id.'/history');
        self::assertIsArray($history['data']);
        self::assertIsArray($history['data'][0]);
        self::assertSame([self::MEMBER, 'api_token', 'Report'], [$history['data'][0]['actor'], $history['data'][0]['path'], $history['data'][0]['pathLabel']]);
    }

    public function testAReadTokenReadsOnly(): void
    {
        $token = $this->issue(ApiKeyScope::Read)->token;

        $this->json('GET', $token, '/api/v1/objects/employee/records');
        self::assertResponseIsSuccessful();
        $problem = $this->json('POST', $token, '/api/v1/objects/employee/records', ['values' => ['name' => 'Eve']]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('This token reads only.', $problem['detail']);

        // Its model says so.
        $object = $this->json('GET', $token, '/api/v1/objects/employee');
        self::assertIsArray($object['fields']);
        self::assertIsArray($object['fields'][0]);
        self::assertFalse($object['fields'][0]['writable']);
        $document = $this->json('GET', $token, '/api/v1/openapi.json');
        self::assertIsArray($document['paths']);
        self::assertIsArray($document['paths']['/objects/employee/records']);
        self::assertSame(['get'], array_keys($document['paths']['/objects/employee/records']));
    }

    /** The router and the firewall decode the path: a check that did not would let the write through. */
    #[TestWith(['/%61pi/v1/objects/employee/records'])]
    #[TestWith(['/api%2Fv1/objects/employee/records'])]
    #[TestWith(['/%61%70%69%2fv1/objects/employee/records'])]
    public function testAReadTokenReadsOnlyHoweverThePathIsWritten(string $path): void
    {
        $token = $this->issue(ApiKeyScope::Read)->token;

        $this->json('GET', $token, $path);
        self::assertResponseIsSuccessful();
        $problem = $this->json('POST', $token, $path, ['values' => ['name' => 'Eve']]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('This token reads only.', $problem['detail']);
    }

    public function testATokenStopsWhenItsMemberMayNoLonger(): void
    {
        $token = $this->issue(ApiKeyScope::Read)->token;
        $rbac = self::getContainer()->get(RbacManagerInterface::class);

        $rbac->revoke(self::MEMBER, Permissions::API_TOKENS);
        $problem = $this->json('GET', $token, '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
        self::assertIsString($problem['detail']);
        self::assertStringContainsString('api.tokens', $problem['detail']);

        $rbac->assign(self::MEMBER, Permissions::API_TOKENS);
        $this->json('GET', $token, '/api/v1/me');
        self::assertResponseIsSuccessful();

        self::getContainer()->get(UserManagerInterface::class)->deactivate(self::MEMBER);
        $this->json('GET', $token, '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testATokenGoesWithItsDeletedAccount(): void
    {
        $token = $this->issue(ApiKeyScope::Read)->token;
        self::getContainer()->get(AccountDeletion::class)->deleteByAdmin(self::MEMBER);

        // The address signs up again and is given the same rights: the old token is not theirs.
        self::createUser(self::MEMBER);
        foreach (['ROLE_CLERK', Permissions::API_TOKENS] as $item) {
            self::getContainer()->get(RbacManagerInterface::class)->assign(self::MEMBER, $item);
        }
        $this->json('GET', $token, '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
        self::assertSame([], self::getContainer()->get(ApiKeyManager::class)->ownedBy(self::MEMBER));
    }

    public function testAPersonalTokenIsNoKey(): void
    {
        $token = $this->issue(ApiKeyScope::Read)->token;
        // The same prefix and secret, sent as a workspace key's: no token.
        $this->json('GET', 'md_'.substr($token, 4), '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
    }

    public function testTheAdminsSeeAndRevokeThem(): void
    {
        $issued = $this->issue(ApiKeyScope::Write);
        self::signIn($this->client, 'admin@example.com', [Permissions::API]);
        $crawler = $this->client->request('GET', '/admin/api-keys');
        self::assertStringContainsString('Personal token of '.self::MEMBER, $crawler->filter('tbody')->text());
        self::assertStringContainsString('mdp_'.$issued->key->prefix, $crawler->filter('tbody')->text());
        $this->client->submit($crawler->filter('tbody')->selectButton('Revoke')->form());
        $this->json('GET', $issued->token, '/api/v1/me');
        self::assertResponseStatusCodeSame(401);

        $list = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('api:key:list'));
        $list->execute([]);
        self::assertStringContainsString('personal token of '.self::MEMBER.' (write)', $list->getDisplay());
    }

    private function issue(ApiKeyScope $scope): IssuedApiKey
    {
        return self::getContainer()->get(ApiKeyManager::class)->createPersonal('Report', self::MEMBER, $scope, 30);
    }

    private function call(string $method, string $token, string $path): void
    {
        $this->client->request($method, $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function json(string $method, string $token, string $path, ?array $body = null): array
    {
        $this->client->request($method, $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json'], content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR));
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);
        $members = [];
        foreach (\is_array($decoded) ? $decoded : [] as $name => $value) {
            $members[(string) $name] = $value;
        }

        return $members;
    }
}
