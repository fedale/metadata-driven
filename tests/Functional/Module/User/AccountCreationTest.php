<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\User;

use App\Module\User\Contract\Dto\CreatedAccount;
use App\Module\User\Contract\Dto\NewAccount;
use App\Module\User\Contract\Dto\PasswordReset;
use App\Module\User\Contract\Exception\UserException;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Contract\WelcomeMailInterface;
use App\Shared\Workspace\CurrentWorkspace;
use App\Shared\Workspace\Workspace;
use App\Shared\Workspace\Workspaces;
use App\Tests\Support\SignsIn;
use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mime\Email;

/**
 * Accounts created for someone else (docs/internal/user-creation-plan.md, phase 1): with a
 * welcome link to choose the password, or with a password given, changed at the first sign-in.
 */
final class AccountCreationTest extends WebTestCase
{
    use SignsIn;

    private const string GIVEN = 'given by the admin 123';
    private const string CHOSEN = 'my very own passphrase';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->clearLimits();
    }

    protected function tearDown(): void
    {
        $this->clearLimits();
        parent::tearDown();
    }

    public function testAWelcomeLinkChoosesThePasswordOfANewAccount(): void
    {
        $account = $this->create(new NewAccount('Anna@Example.com', 'Anna', 'Rossi', workspaceIds: [$this->workspaceId()]));
        self::assertSame('anna@example.com', $account->email);
        $welcome = $account->welcomeLink;
        self::assertInstanceOf(PasswordReset::class, $welcome);
        self::assertEqualsWithDelta((new \DateTimeImmutable('+7 days'))->getTimestamp(), $welcome->expiresAt->getTimestamp(), 60, 'A week.');
        self::assertTrue($this->users()->isActiveMember('anna@example.com', $this->workspaceId()));

        // Before the link nobody signs in: the password is unusable.
        $this->signInWith('anna@example.com', '');
        self::assertResponseRedirects('/login', 302);

        $path = (string) parse_url(self::getContainer()->get(WelcomeMailInterface::class)->link($welcome, $this->workspace()), \PHP_URL_PATH);
        $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Choose your password');
        self::assertSelectorTextContains('main', 'Your account anna@example.com is ready');
        $this->client->submitForm('Save the password', ['password_reset[password][first]' => self::CHOSEN, 'password_reset[password][second]' => self::CHOSEN]);
        self::assertResponseRedirects('/login', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'Your password is saved');
        self::assertFalse($this->changeRequired('anna@example.com'));

        // No forced change after it: the password is the account's own.
        $this->signInWith('anna@example.com', self::CHOSEN);
        $this->client->request('GET', '/account');
        self::assertResponseIsSuccessful();

        // Once.
        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAGivenPasswordIsChangedAtTheFirstSignIn(): void
    {
        $this->create(new NewAccount('anna@example.com', password: self::GIVEN, workspaceIds: [$this->workspaceId()]));
        self::assertTrue($this->changeRequired('anna@example.com'));

        $this->signInWith('anna@example.com', self::GIVEN);
        $this->client->request('GET', '/account');
        self::assertResponseRedirects('/account/password/change', 303);
        $this->client->request('GET', '/o/anything');
        self::assertResponseRedirects('/account/password/change', 303);

        $this->client->request('GET', '/account/password/change');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Choose your password');
        self::assertSelectorExists('a[href="/logout"]');

        $this->client->submitForm('Save my password', ['password[current]' => 'not the given one', 'password[new][first]' => self::CHOSEN, 'password[new][second]' => self::CHOSEN]);
        self::assertResponseStatusCodeSame(422);
        $this->client->submitForm('Save my password', ['password[current]' => self::GIVEN, 'password[new][first]' => 'short', 'password[new][second]' => 'short']);
        self::assertResponseStatusCodeSame(422);
        $this->client->submitForm('Save my password', ['password[current]' => self::GIVEN, 'password[new][first]' => self::CHOSEN, 'password[new][second]' => self::CHOSEN]);
        self::assertResponseRedirects('/', 303);
        self::assertFalse($this->changeRequired('anna@example.com'));

        // Signed in again with it, the pages open; the page of the change leads to the account's.
        $this->client->request('GET', '/account');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.md-flash--success', 'Your password is saved');
        $this->client->request('GET', '/account/password/change');
        self::assertResponseRedirects('/account/security', 303);
    }

    public function testTheConsoleAsksForTheChangeToo(): void
    {
        $this->create(new NewAccount('olga@example.com', password: self::GIVEN));
        $this->users()->setSystemAdmin('olga@example.com', true);
        $this->client->setServerParameter('HTTP_HOST', 'console.localhost');

        $this->signInWith('olga@example.com', self::GIVEN);
        $this->client->request('GET', '/console');
        self::assertResponseRedirects('/account/password/change', 303);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Save my password', ['password[current]' => self::GIVEN, 'password[new][first]' => self::CHOSEN, 'password[new][second]' => self::CHOSEN]);
        self::assertResponseRedirects('/', 303);
        $this->client->request('GET', '/console');
        self::assertResponseIsSuccessful();
    }

    public function testSigningOutStaysPossibleBeforeTheChange(): void
    {
        $this->create(new NewAccount('anna@example.com', password: self::GIVEN, workspaceIds: [$this->workspaceId()]));
        $this->signInWith('anna@example.com', self::GIVEN);

        $this->client->request('GET', '/logout');
        self::assertResponseRedirects('/login');
    }

    public function testAResetClearsTheChangeToo(): void
    {
        $this->create(new NewAccount('anna@example.com', password: self::GIVEN, workspaceIds: [$this->workspaceId()]));
        $reset = $this->users()->requestPasswordReset('anna@example.com');
        self::assertInstanceOf(PasswordReset::class, $reset);
        $this->users()->resetPassword($reset->token, self::CHOSEN);

        self::assertFalse($this->changeRequired('anna@example.com'));
    }

    public function testAnAccountOfNoWorkspaceIsAMemberOfNone(): void
    {
        $this->create(new NewAccount('anna@example.com'));

        self::assertSame([], self::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT m.workspace_id FROM core.workspace_membership m JOIN core.app_user u ON u.id = m.user_id WHERE u.email = ?',
            ['anna@example.com'],
        ));
    }

    public function testATakenEmailOrAShortPasswordIsRefused(): void
    {
        self::createUser('anna@example.com');
        try {
            $this->create(new NewAccount('ANNA@example.com'));
            self::fail('A taken email.');
        } catch (UserException $e) {
            self::assertSame('user.email_taken', $e->text->key);
        }
        try {
            $this->create(new NewAccount('bruno@example.com', password: 'short'));
            self::fail('A short password.');
        } catch (UserException $e) {
            self::assertSame('user.password_too_short', $e->text->key);
        }
    }

    public function testTheCommandLineSendsAWelcomeLink(): void
    {
        $command = $this->command();
        self::assertSame(Command::SUCCESS, $command->execute(['email' => 'anna@example.com', '--first-name' => 'Anna', '--send-link' => true]));
        self::assertStringContainsString('/password/reset/', $command->getDisplay());
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame('Your account is ready', $email->getSubject());
        self::assertEmailTextBodyContains($email, '/password/reset/');
        self::assertTrue($this->changeRequired('anna@example.com'));

        self::assertSame(Command::INVALID, $this->command()->execute(['email' => 'bruno@example.com', '--send-link' => true, '--password' => self::GIVEN]));
    }

    public function testTheCommandLineGivesAPasswordToChange(): void
    {
        self::assertSame(Command::SUCCESS, $this->command()->execute(['email' => 'anna@example.com', '--password' => self::GIVEN, '--must-change' => true]));
        self::assertTrue($this->changeRequired('anna@example.com'));
        self::assertEmailCount(0);

        // Without --must-change, the password is the account's own (the first administrator's).
        self::assertSame(Command::SUCCESS, $this->command()->execute(['email' => 'bruno@example.com', '--password' => self::GIVEN]));
        self::assertFalse($this->changeRequired('bruno@example.com'));
    }

    private function create(NewAccount $account): CreatedAccount
    {
        return $this->users()->createAccount($account);
    }

    private function users(): UserManagerInterface
    {
        return self::getContainer()->get(UserManagerInterface::class);
    }

    private function workspaceId(): string
    {
        return self::getContainer()->get(CurrentWorkspace::class)->id();
    }

    private function workspace(): Workspace
    {
        $workspace = self::getContainer()->get(Workspaces::class)->byId($this->workspaceId());
        self::assertInstanceOf(Workspace::class, $workspace);

        return $workspace;
    }

    private function changeRequired(string $email): bool
    {
        return true === self::getContainer()->get(Connection::class)->fetchOne('SELECT password_change_required FROM core.app_user WHERE email = ?', [$email]);
    }

    private function signInWith(string $email, string $password): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['email' => $email, 'password' => $password]);
    }

    private function command(): CommandTester
    {
        return new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('user:create'));
    }

    private function clearLimits(): void
    {
        $limits = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $limits);
        $limits->clear();
    }
}
