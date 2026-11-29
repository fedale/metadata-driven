<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\User;

use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Notification\Application\NotificationStore;
use App\Module\Notification\Contract\Dto\NotificationMessage;
use App\Module\Notification\Contract\NotifierInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Tests\Support\SignsIn;
use Doctrine\DBAL\Connection;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Fedale\RbacBundle\Enum\AuthItemType;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mime\Email;

/**
 * Deleting an account (docs/access.md, "Deleting your account"): from its page's danger zone, with
 * its email typed and its password, or by a system admin from the command line; refused for the
 * only super admin of a workspace and the only system admin.
 */
final class AccountDeletionTest extends WebTestCase
{
    use SignsIn;

    private KernelBrowser $client;
    private string $email;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        // An address per test: the password's throttling outlives the tests' transactions.
        $this->email = 'anna-'.bin2hex(random_bytes(4)).'@example.com';
    }

    public function testTheDangerZoneOpensTheDialog(): void
    {
        self::signIn($this->client, $this->email);

        $this->client->request('GET', '/account');
        self::assertSelectorTextContains('#danger-zone h2', 'Danger zone');
        self::assertSelectorTextContains('#danger-zone .md-danger-zone h3', 'Delete account');
        self::assertSelectorExists('#danger-zone a[href="/account/delete"]');
        self::assertSelectorExists(\sprintf('#danger-zone[data-account-delete-email-value="%s"] dialog form[action="/account/delete"]', $this->email));
        // Without JavaScript, the same form on a page of its own.
        $this->client->request('GET', '/account/delete');
        self::assertSelectorExists('form input[name=email][placeholder="'.$this->email.'"]');
    }

    public function testDeletesTheAccountAndWhatIsKeptOfIt(): void
    {
        $container = self::getContainer();
        $container->get(RbacManagerInterface::class)->addItem('ROLE_EDITOR_FOR_TEST', AuthItemType::ROLE);
        self::signIn($this->client, $this->email, ['ROLE_EDITOR_FOR_TEST']);
        self::assertSame(['ROLE_EDITOR_FOR_TEST'], $container->get(WorkspaceRolesInterface::class)->assignmentsOf($this->email));
        $container->get(NotifierInterface::class)->notify([$this->email], new NotificationMessage('Invoice 42', null, '/o/invoice/42'), false);
        self::assertSame(1, $container->get(NotificationStore::class)->count($this->email));

        $this->client->request('GET', '/account/delete');
        $this->client->submitForm('Delete account', ['email' => strtoupper($this->email), 'password' => self::PASSWORD]);
        self::assertResponseRedirects('/login');
        self::assertEmailCount(1);
        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);
        self::assertSame($this->email, $message->getTo()[0]->getAddress());
        self::assertEmailTextBodyContains($message, 'Your account was deleted');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'Your account is deleted.');

        $connection = $container->get(Connection::class);
        self::assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM core.app_user WHERE email = ?', [$this->email]));
        self::assertSame([], $container->get(WorkspaceRolesInterface::class)->assignmentsOf($this->email), 'No role left for the address.');
        self::assertSame(0, $container->get(NotificationStore::class)->count($this->email));

        // Signed out, and the password signs no one in.
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login', 302);
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['email' => $this->email, 'password' => self::PASSWORD]);
        $this->client->followRedirect();
        self::assertSelectorExists('.md-flash--error');
    }

    public function testAsksForTheEmailAndThePassword(): void
    {
        self::signIn($this->client, $this->email);

        $this->client->request('GET', '/account/delete');
        $this->client->submitForm('Delete account', ['email' => 'someone@example.com', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.md-flash--error', 'Type the email of your account exactly');

        $this->client->submitForm('Delete account', ['email' => $this->email, 'password' => 'not the password']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.md-flash--error', 'This is not the password of the account.');

        self::assertSame(1, self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM core.app_user WHERE email = ?', [$this->email]));
        self::assertEmailCount(0);
    }

    public function testTheOnlySuperAdminOfAWorkspaceIsNotDeleted(): void
    {
        self::signIn($this->client, $this->email, [Permissions::SUPER_ADMIN_ROLE]);

        $this->client->request('GET', '/account/delete');
        $this->client->submitForm('Delete account', ['email' => $this->email, 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.md-flash--error', 'only super admin of the workspace');

        // With another one, it goes.
        self::createUser('bruno@example.com');
        self::getContainer()->get(RbacManagerInterface::class)->assign('bruno@example.com', Permissions::SUPER_ADMIN_ROLE);
        $this->client->submitForm('Delete account', ['email' => $this->email, 'password' => self::PASSWORD]);
        self::assertResponseRedirects('/login');
    }

    public function testASystemAdminDeletesFromTheCommandLine(): void
    {
        self::createUser($this->email);
        $console = new Application(self::$kernel ?? self::bootKernel());
        $command = new CommandTester($console->find('user:delete'));

        self::assertSame(Command::SUCCESS, $command->execute(['email' => $this->email]));
        self::assertStringContainsString('--force', $command->getDisplay());
        $connection = self::getContainer()->get(Connection::class);
        self::assertSame(1, $connection->fetchOne('SELECT COUNT(*) FROM core.app_user WHERE email = ?', [$this->email]), 'Nothing without --force.');

        self::assertSame(Command::SUCCESS, $command->execute(['email' => $this->email, '--force' => true]));
        self::assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM core.app_user WHERE email = ?', [$this->email]));
    }

    public function testTheOnlySystemAdminIsNotDeleted(): void
    {
        self::createUser($this->email);
        $users = self::getContainer()->get(UserManagerInterface::class);
        foreach ($users->systemAdmins() as $admin) {
            $users->setSystemAdmin($admin, false);
        }
        $users->setSystemAdmin($this->email, true);

        $command = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('user:delete'));
        self::assertSame(Command::FAILURE, $command->execute(['email' => $this->email, '--force' => true]));
        self::assertStringContainsString('only system admin', $command->getDisplay());
    }
}
