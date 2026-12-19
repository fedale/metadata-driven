<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Admin;

use App\Module\Access\Contract\AccessSetupInterface;
use App\Module\User\Contract\Dto\NewAccount;
use App\Module\User\Contract\UserManagerInterface;
use App\Shared\Workspace\Workspace;
use App\Shared\Workspace\Workspaces;
use App\Tests\Support\ReadsSystemAdminLog;
use App\Tests\Support\SignsIn;
use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;

/**
 * The installation's accounts on the console (docs/internal/user-creation-plan.md, phase 2): the
 * list, a new account for any workspaces with its roles, an address that has an account, a
 * welcome link sent again.
 */
final class ConsoleAccountTest extends WebTestCase
{
    use ReadsSystemAdminLog;
    use SignsIn;

    private const string GIVEN = 'given by the console 42';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->clearLimits();
        // The default workspace's roles, the super admin's among them.
        self::getContainer()->get(AccessSetupInterface::class)->syncAll();
    }

    protected function tearDown(): void
    {
        $this->clearLimits();
        parent::tearDown();
    }

    public function testListsAndSearchesTheAccounts(): void
    {
        self::createUser('anna@example.com');
        self::createUser('bruno@example.com');
        $this->signInAsSystemAdmin();

        $this->client->request('GET', '/console');
        self::assertSelectorExists('.md-topbar a[href="/console/accounts"]');
        $this->client->request('GET', '/console/accounts');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main table', 'anna@example.com');
        self::assertSelectorTextContains('main table', 'bruno@example.com');
        self::assertSelectorTextContains('main table', 'olga@example.com');

        $this->client->request('GET', '/console/accounts?q=ANNA');
        self::assertSelectorTextContains('main table', 'anna@example.com');
        self::assertSelectorTextNotContains('main table', 'bruno@example.com');

        // A wildcard of LIKE is a character like the others.
        $this->client->request('GET', '/console/accounts?q=%25');
        self::assertSelectorTextContains('main', 'No account.');
    }

    public function testCreatesAnAccountWithAWelcomeLinkAndItsRoles(): void
    {
        $this->signInAsSystemAdmin();
        $this->client->request('GET', '/console/workspaces/default');
        $this->client->clickLink('Create account');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="new_account[ws_default][member]"][checked]');

        $this->client->submitForm('Create the account', [
            'new_account[email]' => 'Dora@Example.com',
            'new_account[first_name]' => 'Dora',
            'new_account[mode]' => 'link',
            'new_account[ws_default][roles]' => ['ROLE_SUPER_ADMIN'],
        ]);
        self::assertResponseRedirects('/console/accounts?q=dora@example.com', 303);
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame('dora@example.com', $email->getTo()[0]->getAddress());
        self::assertSame('Your account is ready', $email->getSubject());
        $line = self::systemAdminLine('account.created');
        self::assertSame(['email' => 'dora@example.com'], $line->context['subject']);
        self::assertSame(['password' => 'welcome_link', 'workspaces' => [['workspace' => 'default', 'roles' => ['ROLE_SUPER_ADMIN']]]], $line->context['details']);

        $crawler = $this->client->followRedirect();
        $link = (string) $crawler->filter('.md-flash input[readonly]')->attr('value');
        self::assertStringStartsWith('http://localhost/password/reset/', $link);
        self::assertEmailTextBodyContains($email, $link);
        self::assertSelectorTextContains('main table', 'Password not chosen yet');
        self::assertTrue($this->users()->isActiveMember('dora@example.com', $this->default()->id));
        self::assertSame(['ROLE_SUPER_ADMIN'], $this->rolesIn($this->default(), 'dora@example.com'));
    }

    public function testCreatesAnAccountWithAPasswordGivenAndNoWorkspace(): void
    {
        $this->signInAsSystemAdmin();
        $this->client->request('GET', '/console/accounts/new');
        self::assertSelectorExists('[data-controller="password-generator"] input[data-password-generator-target="input"]');

        // The password mode needs one.
        $this->client->submitForm('Create the account', ['new_account[email]' => 'dora@example.com', 'new_account[mode]' => 'password']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'Type or generate the password to give');
        $this->client->submitForm('Create the account', ['new_account[email]' => 'dora@example.com', 'new_account[mode]' => 'password', 'new_account[password]' => 'short']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', '12 characters');

        $this->client->submitForm('Create the account', ['new_account[email]' => 'dora@example.com', 'new_account[mode]' => 'password', 'new_account[password]' => self::GIVEN]);
        self::assertResponseRedirects('/console/accounts?q=dora@example.com', 303);
        self::assertEmailCount(0);
        self::assertSame(['password' => 'given', 'workspaces' => []], self::systemAdminLine('account.created')->context['details']);
        self::assertTrue($this->changeRequired('dora@example.com'));
        self::assertFalse($this->users()->isActiveMember('dora@example.com', $this->default()->id));
    }

    public function testAnAddressThatHasAnAccountIsAddedToTheWorkspacesInstead(): void
    {
        $this->users()->createAccount(new NewAccount('dora@example.com', password: self::GIVEN));
        $this->signInAsSystemAdmin();
        $this->client->request('GET', '/console/accounts/new');
        self::assertSelectorNotExists('button[name="new_account[add_existing]"]');

        $form = [
            'new_account[email]' => 'DORA@example.com',
            'new_account[mode]' => 'link',
            'new_account[ws_default][member]' => true,
            'new_account[ws_default][roles]' => ['ROLE_SUPER_ADMIN'],
        ];
        $this->client->submitForm('Create the account', $form);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'This address has an account already');
        $details = self::systemAdminLine('account.created')->context['details'];
        self::assertIsArray($details);
        self::assertSame('user.email_taken', $details['reason']);

        $this->client->submitForm('Add it to the workspaces ticked', $form);
        self::assertResponseRedirects('/console/accounts?q=dora@example.com', 303);
        self::assertEmailCount(0);
        self::assertSame(['email' => 'dora@example.com'], self::systemAdminLine('member.added')->context['subject']);
        self::assertTrue($this->users()->isActiveMember('dora@example.com', $this->default()->id));
        self::assertSame(['ROLE_SUPER_ADMIN'], $this->rolesIn($this->default(), 'dora@example.com'));
        // Nothing of the account changed: its password is the one it had.
        self::assertTrue($this->changeRequired('dora@example.com'));
    }

    public function testSendsTheWelcomeLinkAgainOnlyToAnAccountThatHasNotChosenItsPassword(): void
    {
        $this->users()->createAccount(new NewAccount('dora@example.com', workspaceIds: [$this->default()->id]));
        self::createUser('anna@example.com');
        $this->signInAsSystemAdmin();

        $this->client->request('GET', '/console/accounts?q=example.com');
        self::assertCount(1, $this->client->getCrawler()->filter('form[name="welcome_link"]'), 'For Dora only.');
        $this->client->submitForm('Send the link again');
        self::assertResponseRedirects('/console/accounts?q=dora@example.com', 303);
        self::assertEmailCount(1);
        self::assertSame(['email' => 'dora@example.com'], self::systemAdminLine('account.welcome_link_sent')->context['subject']);
        $this->client->followRedirect();
        self::assertSelectorExists('.md-flash input[readonly][value^="http://localhost/password/reset/"]');

        // Anna chose hers: the link is refused, even posted by hand.
        $this->client->request('GET', '/console/accounts?q=dora');
        $token = (string) $this->client->getCrawler()->filter('form[name="welcome_link"] input[name="welcome_link[_token]"]')->attr('value');
        $this->client->request('POST', '/console/accounts/welcome', ['welcome_link' => ['email' => 'anna@example.com', '_token' => $token]]);
        self::assertResponseRedirects('/console/accounts?q=anna@example.com', 303);
        self::assertEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--error', 'This account has chosen its password');
    }

    public function testTheAccountsAreTheConsolesOnly(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/console/accounts');
        self::assertResponseStatusCodeSame(404);
    }

    private function signInAsSystemAdmin(): void
    {
        self::createUser('olga@example.com');
        $this->users()->setSystemAdmin('olga@example.com', true);
        $this->client->setServerParameter('HTTP_HOST', 'console.localhost');
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['email' => 'olga@example.com', 'password' => self::PASSWORD]);
        self::assertResponseRedirects('/', 302);
    }

    private function users(): UserManagerInterface
    {
        return self::getContainer()->get(UserManagerInterface::class);
    }

    private function default(): Workspace
    {
        $workspace = self::getContainer()->get(Workspaces::class)->bySlug('default');
        self::assertInstanceOf(Workspace::class, $workspace);

        return $workspace;
    }

    /**
     * @return list<string>
     */
    private function rolesIn(Workspace $workspace, string $email): array
    {
        /** @var list<string> $roles */
        $roles = self::getContainer()->get(Connection::class)->fetchFirstColumn(\sprintf('SELECT item_name FROM %s.auth_assignment WHERE user_id = ? ORDER BY item_name', $workspace->dataSchema), [$email]);

        return $roles;
    }

    private function changeRequired(string $email): bool
    {
        return true === self::getContainer()->get(Connection::class)->fetchOne('SELECT password_change_required FROM core.app_user WHERE email = ?', [$email]);
    }

    private function clearLimits(): void
    {
        $limits = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $limits);
        $limits->clear();
    }
}
