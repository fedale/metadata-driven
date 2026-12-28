<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Api;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Api\Application\ApiKeyManager;
use App\Module\Api\Application\IssuedApiKey;
use App\Module\Api\Application\Security\ApiKeyUser;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\FieldAccessInterface;
use App\Module\User\Application\Deletion\AccountDeletion;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Shared\Workspace\CurrentWorkspace;
use App\Tests\Support\CreatesWorkspaces;
use App\Tests\Support\SignsIn;
use Doctrine\DBAL\Connection;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * The API keys and the door (phase 0 of docs/internal/rest-api-plan.md): a key per request,
 * acting as its role, as long as whoever made it can still give it; problem details for every
 * error; a rate limit per key (app.api.rate_limit, 30 in the tests).
 *
 * Employees, a clerk role reading them, their salary restricted for reading.
 */
final class ApiKeyTest extends WebTestCase
{
    use CreatesWorkspaces;
    use SignsIn;

    private const string MAKER = 'maker@example.com';

    private const string NO_LONGER_GIVEN = 'The API key acts as ROLE_CLERK, which whoever made it can no longer give (or they left the workspace, or their account was deactivated).';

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
        $roles = self::getContainer()->get(WorkspaceRolesInterface::class);
        $roles->createRole('ROLE_CLERK', 'Clerk', [Permissions::record('employee', RecordAction::Read)]);
        $roles->createRole('ROLE_BOSS', 'Boss', [Permissions::record('employee', RecordAction::Update)]);
        // The maker holds the clerk role, and may give it; not the boss role. Not signed in: an
        // API request never is.
        self::createUser(self::MAKER);
        foreach ([Permissions::API, 'ROLE_CLERK'] as $item) {
            self::getContainer()->get(RbacManagerInterface::class)->assign(self::MAKER, $item);
        }
    }

    public function testWithoutAKey(): void
    {
        $this->client->request('GET', '/api/v1/me');

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer');
        self::assertSame(401, $this->problem()['status']);
    }

    public function testASignedInUserIsNoKey(): void
    {
        $this->signInAsMaker();
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();

        // The session's cookie means nothing to the API.
        $this->client->request('GET', '/api/v1/me');

        self::assertResponseStatusCodeSame(401);
    }

    public function testAWrongKey(): void
    {
        $issued = $this->issue();

        foreach (['nothing', 'md_'.$issued->key->prefix.'_'.str_repeat('a', 43), 'md_000000000000_'.str_repeat('a', 43)] as $token) {
            $this->call($token);
            self::assertResponseStatusCodeSame(401, $token);
            self::assertSame('The API key is not valid.', $this->problem()['detail']);
            self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer error="invalid_token"');
        }
    }

    public function testWhoTheKeyIs(): void
    {
        $issued = $this->issue();

        $this->call($issued->token);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $me = $this->json();
        self::assertSame('ROLE_CLERK', $me['role']);
        self::assertIsArray($me['key']);
        self::assertSame(['id' => $issued->key->id, 'name' => 'Shop sync', 'prefix' => $issued->key->prefix, 'createdBy' => self::MAKER], array_intersect_key($me['key'], ['id' => 0, 'name' => 0, 'prefix' => 0, 'createdBy' => 0]));
        self::assertSame(['slug' => 'default', 'name' => 'Default'], $me['workspace']);
        // Its last use, and from where.
        $key = self::getContainer()->get(ApiKeyManager::class)->find($issued->key->id);
        self::assertNotNull($key?->lastUsedAt);
        self::assertSame('127.0.0.1', $key->lastUsedIp);
    }

    public function testARevokedKey(): void
    {
        $issued = $this->issue();
        self::assertTrue(self::getContainer()->get(ApiKeyManager::class)->revoke($issued->key->id));

        $this->call($issued->token);
        self::assertResponseStatusCodeSame(401);
        self::assertSame('The API key was revoked.', $this->problem()['detail']);
    }

    public function testAnExpiredKey(): void
    {
        $issued = $this->issue(expiresInDays: 30);
        $this->call($issued->token);
        self::assertResponseIsSuccessful();
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE core.api_key SET expires_at = NOW() - INTERVAL '1 second' WHERE id = ?", [$issued->key->id]);

        $this->call($issued->token);
        self::assertResponseStatusCodeSame(401);
        self::assertSame('The API key has expired.', $this->problem()['detail']);
    }

    public function testAKeyStopsWhenItsMakerCanNoLongerGiveItsRole(): void
    {
        $issued = $this->issue();
        self::getContainer()->get(RbacManagerInterface::class)->revoke(self::MAKER, 'ROLE_CLERK');

        $this->call($issued->token);
        self::assertResponseStatusCodeSame(401);
        self::assertSame(self::NO_LONGER_GIVEN, $this->problem()['detail']);
    }

    public function testAKeyStopsWhenItsMakerLeavesOrIsDeactivated(): void
    {
        $users = self::getContainer()->get(UserManagerInterface::class);
        $workspace = self::getContainer()->get(CurrentWorkspace::class)->id();
        $issued = $this->issue();

        // Their roles stay, unused: the key stops all the same.
        $users->deactivate(self::MAKER);
        $this->call($issued->token);
        self::assertResponseStatusCodeSame(401);
        self::assertSame(self::NO_LONGER_GIVEN, $this->problem()['detail']);
        $users->activate(self::MAKER);
        $this->call($issued->token);
        self::assertResponseIsSuccessful();

        $users->removeFromWorkspace(self::MAKER, $workspace);
        $this->call($issued->token);
        self::assertResponseStatusCodeSame(401);
    }

    public function testAKeyIsRevokedWithItsMakersDeletedAccount(): void
    {
        $issued = $this->issue();
        self::getContainer()->get(AccountDeletion::class)->deleteByAdmin(self::MAKER);

        // The address signs up again and is given the same rights: the key stays revoked.
        self::createUser(self::MAKER);
        foreach ([Permissions::API, 'ROLE_CLERK'] as $item) {
            self::getContainer()->get(RbacManagerInterface::class)->assign(self::MAKER, $item);
        }
        $this->call($issued->token);
        self::assertResponseStatusCodeSame(401);
        self::assertSame('The API key was revoked.', $this->problem()['detail']);
    }

    public function testNoOneMakesAKeyWithARoleTheyMayNotGive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('You cannot give the role ROLE_BOSS');

        self::getContainer()->get(ApiKeyManager::class)->create('Boss', 'ROLE_BOSS', null, self::MAKER);
    }

    public function testAKeyIsItsWorkspacesOnly(): void
    {
        $container = self::getContainer();
        $default = $this->issue();
        $acme = self::createWorkspace($container, 'acme', 'Acme');
        self::useWorkspace($container, $acme);

        $this->client->request('GET', '/api/v1/me', server: ['HTTP_HOST' => 'acme.localhost', 'HTTP_AUTHORIZATION' => 'Bearer '.$default->token]);
        self::assertResponseStatusCodeSame(401);
        self::assertSame('The API key is not valid.', $this->problem()['detail']);
    }

    public function testTheKeyActsAsItsRole(): void
    {
        $container = self::getContainer();
        $issued = $this->issue();
        $user = new ApiKeyUser($issued->key);
        $container->get(TokenStorageInterface::class)->setToken(new PostAuthenticationToken($user, 'api', $user->getRoles()));

        $access = $container->get(AccessCheckerInterface::class);
        self::assertTrue($access->canRecords('employee', RecordAction::Read));
        self::assertFalse($access->canRecords('employee', RecordAction::Update));
        self::assertFalse($access->holds(Permissions::API), 'Not its maker\'s other permissions');
        // A restricted field: hidden, as from a member holding the role only.
        $object = $container->get(MetadataRegistryInterface::class)->getObject('employee');
        $fields = $container->get(FieldAccessInterface::class);
        self::assertFalse($fields->canRead($object, $object->field('salary')));
        self::assertTrue($fields->canRead($object, $object->field('name')));
    }

    public function testTheRateLimit(): void
    {
        $issued = $this->issue();

        for ($i = 30; $i > 0; --$i) {
            $this->call($issued->token);
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('RateLimit-Remaining', (string) ($i - 1));
        }
        $this->call($issued->token);
        self::assertResponseStatusCodeSame(429);
        self::assertResponseHasHeader('Retry-After');
        self::assertSame('This key may make 30 requests a minute.', $this->problem()['detail']);
        // Another key has its own count.
        $this->call($this->issue()->token);
        self::assertResponseIsSuccessful();
    }

    public function testAnEncodedPathIsCountedAndAnsweredAsAnyOther(): void
    {
        $issued = $this->issue();
        $server = ['HTTP_AUTHORIZATION' => 'Bearer '.$issued->token];

        $this->call($issued->token);
        self::assertResponseHeaderSame('RateLimit-Remaining', '29');
        $this->client->request('GET', '/%61pi/v1/me', server: $server);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('RateLimit-Remaining', '28');
        $this->client->request('GET', '/%6Dcp', server: $server);
        self::assertResponseHeaderSame('RateLimit-Remaining', '27');

        $this->client->request('GET', '/%61pi/v1/nothing', server: $server);
        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
    }

    public function testErrorsAreProblems(): void
    {
        $issued = $this->issue();

        $this->client->request('GET', '/api/v1/nothing', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$issued->token]);
        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        $this->client->request('DELETE', '/api/v1/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$issued->token]);
        self::assertResponseStatusCodeSame(405);
        self::assertSame(405, $this->problem()['status']);
    }

    public function testTheAdminPage(): void
    {
        $this->signInAsMaker();
        $crawler = $this->client->request('GET', '/admin/api-keys');
        self::assertResponseIsSuccessful();
        // Only the roles the maker may give.
        self::assertSame(['', 'ROLE_CLERK'], $crawler->filter('select[name="api_key[role]"] option')->each(static fn ($option): string => (string) $option->attr('value')));

        $this->client->submitForm('Make the key', ['api_key[name]' => 'Shop sync', 'api_key[role]' => 'ROLE_CLERK', 'api_key[expires]' => '90']);
        self::assertResponseRedirects('/admin/api-keys');
        $crawler = $this->client->followRedirect();
        $token = $crawler->filter('[data-api-token]')->text();
        // With its copy button, copying the same text.
        self::assertSame($token, $crawler->filter('[data-controller="clipboard"]')->attr('data-clipboard-text-value'));
        self::assertCount(1, $crawler->filter('[data-controller="clipboard"] button[data-action="clipboard#copy"]'));
        self::assertStringStartsWith('md_', $token);
        self::assertStringContainsString('Shop sync', $crawler->filter('tbody')->text());
        // Shown once.
        $crawler = $this->client->request('GET', '/admin/api-keys');
        self::assertCount(0, $crawler->filter('[data-api-token]'));

        $this->call($token);
        self::assertResponseIsSuccessful();

        $crawler = $this->client->request('GET', '/admin/api-keys');
        $this->client->submit($crawler->filter('tbody')->selectButton('Revoke')->form());
        self::assertResponseRedirects('/admin/api-keys');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Revoked', $crawler->filter('tbody')->text());
        $this->call($token);
        self::assertResponseStatusCodeSame(401);
    }

    public function testTheAdminPageNeedsItsPermission(): void
    {
        self::signIn($this->client, 'clerk@example.com', ['ROLE_CLERK']);

        $this->client->request('GET', '/admin/api-keys');
        self::assertResponseStatusCodeSame(403);
        $crawler = $this->client->request('GET', '/');
        self::assertCount(0, $crawler->filter('a[href="/admin/api-keys"]'));
    }

    public function testTheConsole(): void
    {
        $application = new Application(self::$kernel ?? self::bootKernel());
        $create = new CommandTester($application->find('api:key:create'));

        // The command line's key: any role of the workspace, the boss's included.
        $create->execute(['name' => 'Nightly export', 'role' => 'ROLE_BOSS', '--expires' => '7']);
        $create->assertCommandIsSuccessful();
        preg_match('/^md_[0-9a-f]{12}_\S{43}$/m', $create->getDisplay(), $match);
        $token = $match[0] ?? '';
        self::assertNotSame('', $token, 'The token, printed once');
        $this->call($token);
        self::assertResponseIsSuccessful();
        self::assertSame('ROLE_BOSS', $this->json()['role']);

        $create->execute(['name' => 'Nothing', 'role' => 'ROLE_NOTHING']);
        self::assertSame(2, $create->getStatusCode());

        $list = new CommandTester($application->find('api:key:list'));
        $list->execute([]);
        self::assertStringContainsString('Nightly export', $list->getDisplay());
        self::assertStringContainsString('command line', $list->getDisplay());

        $id = self::getContainer()->get(ApiKeyManager::class)->all()[0]->id;
        $revoke = new CommandTester($application->find('api:key:revoke'));
        $revoke->execute(['id' => $id]);
        $revoke->assertCommandIsSuccessful();
        $this->call($token);
        self::assertResponseStatusCodeSame(401);
    }

    private function signInAsMaker(): void
    {
        $this->client->loginUser(self::getContainer()->get(UserProvider::class)->loadUserByIdentifier(self::MAKER));
    }

    private function issue(?int $expiresInDays = null): IssuedApiKey
    {
        return self::getContainer()->get(ApiKeyManager::class)->create('Shop sync', 'ROLE_CLERK', $expiresInDays, self::MAKER);
    }

    private function call(string $token): void
    {
        $this->client->request('GET', '/api/v1/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        $members = [];
        foreach ($body as $name => $value) {
            $members[(string) $name] = $value;
        }

        return $members;
    }

    /**
     * @return array<string, mixed>
     */
    private function problem(): array
    {
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');

        return $this->json();
    }
}
