<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\Workspace;

use App\Module\Access\Contract\Permissions;
use App\Shared\Infrastructure\Workspace\ConnectionCurrentWorkspace;
use App\Shared\Infrastructure\Workspace\WorkspaceSessionSql;
use App\Shared\Infrastructure\Workspace\WorkspaceSwitcher;
use Doctrine\DBAL\Connection;
use Fedale\RbacBundle\Contract\AssignmentStorageInterface;
use Fedale\RbacBundle\Contract\ItemStorageInterface;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Fedale\RbacBundle\Contract\RuleStorageInterface;
use Fedale\RbacBundle\Enum\AuthItemType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Only the workspaces' schemas have the tables of roles and permissions: with no workspace
 * selected, nobody has any, and no table is looked for.
 */
final class RbacWithoutWorkspaceTest extends KernelTestCase
{
    private const string EMAIL = 'anna@example.com';

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get(Connection::class);
        $rbac = self::getContainer()->get(RbacManagerInterface::class);
        if (null === self::getContainer()->get(ItemStorageInterface::class)->getItem(Permissions::SUPER_ADMIN_ROLE)) {
            $rbac->addItem(Permissions::SUPER_ADMIN_ROLE, AuthItemType::ROLE);
        }
        $rbac->assign(self::EMAIL, Permissions::SUPER_ADMIN_ROLE);
    }

    public function testAWorkspacesRolesAreRead(): void
    {
        self::assertNotNull(self::getContainer()->get(ItemStorageInterface::class)->getItem(Permissions::SUPER_ADMIN_ROLE));
        self::assertSame([Permissions::SUPER_ADMIN_ROLE], self::getContainer()->get(AssignmentStorageInterface::class)->getAssignments(self::EMAIL));
    }

    public function testTheSystemSessionHasNone(): void
    {
        self::getContainer()->get(WorkspaceSwitcher::class)->system();

        $this->assertNoRoles();
    }

    public function testASessionThatLostItsWorkspaceHasNone(): void
    {
        $this->connection->executeStatement(WorkspaceSessionSql::none());
        self::getContainer()->get(ConnectionCurrentWorkspace::class)->reset();

        $this->assertNoRoles();
    }

    private function assertNoRoles(): void
    {
        self::assertNull($this->connection->fetchOne("SELECT to_regclass('auth_item')"), 'No table to find.');

        $items = self::getContainer()->get(ItemStorageInterface::class);
        self::assertNull($items->getItem(Permissions::SUPER_ADMIN_ROLE));
        self::assertSame([], [...$items->allItems()]);
        self::assertSame([], $items->getChildren(Permissions::SUPER_ADMIN_ROLE));
        self::assertSame([], $items->getParents(Permissions::SUPER_ADMIN_ROLE));
        self::assertSame([], self::getContainer()->get(AssignmentStorageInterface::class)->getAssignments(self::EMAIL));
        self::assertNull(self::getContainer()->get(RuleStorageInterface::class)->getRule('any'));
    }
}
