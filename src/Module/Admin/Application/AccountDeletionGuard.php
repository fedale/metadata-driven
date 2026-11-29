<?php

declare(strict_types=1);

namespace App\Module\Admin\Application;

use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\User\Contract\Event\AccountDeleting;
use App\Module\User\Contract\Event\AccountDeletionRequested;
use App\Shared\Message\Message;
use App\Shared\Workspace\Workspaces;
use App\Shared\Workspace\WorkspaceSessions;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * An account being deleted, and the RBAC tables of every workspace (each in its own schema, read in
 * its session): refused while it is a workspace's only super admin, which would be left with
 * nobody to manage it; then every assignment of its email revoked, so that the address signing up
 * again gets none of them.
 */
final class AccountDeletionGuard
{
    public function __construct(
        private readonly Workspaces $workspaces,
        private readonly WorkspaceSessions $sessions,
        private readonly WorkspaceRolesInterface $roles,
    ) {
    }

    #[AsEventListener]
    public function refuseTheLastSuperAdmin(AccountDeletionRequested $event): void
    {
        foreach ($this->workspaces->all() as $workspace) {
            $admins = $this->sessions->within($workspace, fn (): array => $this->roles->assigneesOf(Permissions::SUPER_ADMIN_ROLE));
            if ([$event->email] === $admins) {
                $event->refuse(new Message('user.deletion.only_super_admin', 'It is the only super admin of the workspace "%workspace%": give the role to someone else first.', ['workspace' => $workspace->name]));
            }
        }
    }

    #[AsEventListener]
    public function revokeTheAssignments(AccountDeleting $event): void
    {
        foreach ($this->workspaces->all() as $workspace) {
            $this->sessions->within($workspace, fn () => $this->roles->revokeAll($event->email));
        }
    }
}
