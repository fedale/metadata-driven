<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Portal;

use App\Module\Portal\Application\PortalAccess;
use App\Module\Portal\Domain\Model\PortalIdentityStatus;
use App\Shared\Infrastructure\Workspace\WorkspaceRegistry;
use App\Shared\Workspace\Workspace;
use App\Tests\Support\CreatesPortalCustomers;
use App\Tests\Support\CreatesWorkspaces;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Portal identities belong to one workspace (its data schema), and the portal:* commands work on
 * the current one.
 */
final class PortalWorkspacesAndConsoleTest extends KernelTestCase
{
    use CreatesPortalCustomers;
    use CreatesWorkspaces;

    public function testANewWorkspaceHasItsOwnPortalTablesAndIdentities(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        self::createCustomers($container);
        $container->get(PortalAccess::class)->give('customer', self::createCustomer($container, 'Mario', 'mario@example.com'));

        $globex = self::createWorkspace($container, 'globex', 'Globex');
        $tables = $container->get(Connection::class)->fetchFirstColumn('SELECT table_name FROM information_schema.tables WHERE table_schema = ? AND table_name LIKE ? ORDER BY table_name', [$globex->dataSchema, 'portal\_%']);
        self::assertSame(['portal_identity', 'portal_login_field', 'portal_object', 'portal_password_link', 'portal_signup'], $tables);

        self::useWorkspace($container, $globex);
        self::assertNull($container->get(PortalAccess::class)->byEmail('customer', 'mario@example.com'));
        // The same address may sign in to another workspace's portal, as another identity.
        self::createCustomers($container);
        $container->get(PortalAccess::class)->give('customer', self::createCustomer($container, 'Mario', 'mario@example.com'));
        self::assertCount(1, $container->get(PortalAccess::class)->all());

        $default = $container->get(WorkspaceRegistry::class)->bySlug('default');
        self::assertInstanceOf(Workspace::class, $default);
        self::useWorkspace($container, $default);
        self::assertCount(1, $container->get(PortalAccess::class)->all());
    }

    public function testTheCommandsEnableInviteListAndDeactivate(): void
    {
        $application = new Application(self::bootKernel());
        $container = self::getContainer();
        self::createCustomers($container, portal: false);
        $id = self::createCustomer($container, 'Mario', 'mario@example.com');

        $enable = new CommandTester($application->find('portal:object:enable'));
        self::assertSame(Command::INVALID, $enable->execute(['object' => 'customer', 'email-field' => 'name']));
        self::assertSame(Command::INVALID, $enable->execute(['object' => 'customer', 'email-field' => 'email', '--login-field' => ['name']]));
        self::assertSame(Command::SUCCESS, $enable->execute(['object' => 'customer', 'email-field' => 'email']));
        self::assertStringContainsString('/portal/customer/login', $enable->getDisplay());

        $invite = new CommandTester($application->find('portal:identity:invite'));
        // The password asked hidden, too short: refused, nothing given.
        $invite->setInputs(['short']);
        self::assertSame(Command::INVALID, $invite->execute(['object' => 'customer', 'record' => $id, '--password' => true]));
        self::assertNull($container->get(PortalAccess::class)->ofRecord('customer', $id));
        self::assertSame(Command::SUCCESS, $invite->execute(['object' => 'customer', 'record' => $id]));
        self::assertEmailCount(1);
        // Again: the invitation is sent again.
        self::assertSame(Command::SUCCESS, $invite->execute(['object' => 'customer', 'record' => $id]));
        self::assertEmailCount(2);

        $list = new CommandTester($application->find('portal:identity:list'));
        $list->execute([]);
        self::assertStringContainsString('mario@example.com', $list->getDisplay());
        self::assertStringContainsString('invited', $list->getDisplay());

        $deactivate = new CommandTester($application->find('portal:identity:deactivate'));
        self::assertSame(Command::SUCCESS, $deactivate->execute(['object' => 'customer', 'email' => 'MARIO@example.com']));
        self::assertSame(PortalIdentityStatus::Deactivated, $container->get(PortalAccess::class)->byEmail('customer', 'mario@example.com')?->status());
        self::assertSame(Command::INVALID, $deactivate->execute(['object' => 'customer', 'email' => 'nobody@example.com']));

        $disable = new CommandTester($application->find('portal:object:disable'));
        self::assertSame(Command::FAILURE, $disable->execute(['object' => 'customer']));
    }
}
