<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Access;

use App\Module\Access\Contract\WorkspaceRolesInterface;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What a package's install and upgrade do to roles through WorkspaceRoles: their children set
 * at once, a rename, a description.
 */
final class WorkspaceRolesTest extends KernelTestCase
{
    public function testSetsTheChildRolesAndRefusesACircle(): void
    {
        $roles = $this->roles();
        foreach (['ROLE_CLERK', 'ROLE_VIEWER', 'ROLE_AUDITOR'] as $role) {
            $roles->createRole($role, null, []);
        }

        $roles->setChildRoles('ROLE_CLERK', ['ROLE_VIEWER', 'ROLE_AUDITOR']);
        $roles->setChildRoles('ROLE_CLERK', ['ROLE_AUDITOR']);
        self::assertSame(['ROLE_AUDITOR'], $roles->childRolesOf('ROLE_CLERK'));

        $this->expectExceptionMessage('"ROLE_CLERK" contains "ROLE_AUDITOR" already: a role can\'t contain a role containing it.');
        $roles->setChildRoles('ROLE_AUDITOR', ['ROLE_CLERK']);
    }

    public function testRefusesAChildThatIsNoRole(): void
    {
        $this->roles()->createRole('ROLE_CLERK', null, []);

        $this->expectExceptionMessage('"ROLE_NOBODY" is no role of this workspace.');
        $this->roles()->setChildRoles('ROLE_CLERK', ['ROLE_NOBODY']);
    }

    public function testARenamedRoleKeepsItsMembersAndItsPlace(): void
    {
        $roles = $this->roles();
        $roles->createRole('ROLE_CLERK', null, []);
        $roles->createRole('ROLE_VIEWER', 'Viewer', []);
        $roles->setChildRoles('ROLE_CLERK', ['ROLE_VIEWER']);
        self::getContainer()->get(RbacManagerInterface::class)->assign('ada@example.com', 'ROLE_VIEWER');

        $roles->renameRole('ROLE_VIEWER', 'ROLE_READER');
        $roles->describeRole('ROLE_READER', 'Reader');

        self::assertSame(['ROLE_READER'], $roles->childRolesOf('ROLE_CLERK'));
        self::assertSame(['ada@example.com'], $roles->assigneesOf('ROLE_READER'));
        self::assertSame(['ROLE_CLERK' => null, 'ROLE_READER' => 'Reader'], $roles->roles());
    }

    public function testRefusesARenameToAMalformedOrTakenName(): void
    {
        $roles = $this->roles();
        $roles->createRole('ROLE_CLERK', null, []);
        $roles->createRole('ROLE_VIEWER', null, []);

        foreach (['ROLE_VIEWER' => 'There is a "ROLE_VIEWER" already.', 'viewer' => '"viewer" is no role name: ROLE_ and capital letters, digits or underscores, 64 characters at most.'] as $name => $message) {
            try {
                $roles->renameRole('ROLE_CLERK', $name);
                self::fail('Refused.');
            } catch (\InvalidArgumentException $e) {
                self::assertSame($message, $e->getMessage());
            }
        }
    }

    private function roles(): WorkspaceRolesInterface
    {
        return self::getContainer()->get(WorkspaceRolesInterface::class);
    }
}
