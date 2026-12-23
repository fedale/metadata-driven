<?php

declare(strict_types=1);

namespace App\Module\Admin\Application;

use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\User\Contract\Event\AccountEmailChanged;
use App\Shared\Workspace\Workspaces;
use App\Shared\Workspace\WorkspaceSessions;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * A member's new email, and the RBAC tables of every workspace (each in its own schema, changed in
 * its session): their roles and permissions follow it. Left behind, they would be lost to the
 * member, and given to whoever signs up with the old address later.
 */
#[AsEventListener]
final readonly class MoveAssignmentsToNewEmail
{
    public function __construct(
        private Workspaces $workspaces,
        private WorkspaceSessions $sessions,
        private WorkspaceRolesInterface $roles,
    ) {
    }

    public function __invoke(AccountEmailChanged $event): void
    {
        foreach ($this->workspaces->all() as $workspace) {
            $this->sessions->within($workspace, fn () => $this->roles->moveAssignments($event->email, $event->newEmail));
        }
    }
}
