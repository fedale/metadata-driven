<?php

declare(strict_types=1);

namespace App\Module\Admin\Application;

use App\Module\Access\Contract\AccessSetupInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Shared\Transaction\TransactionRunner;
use App\Shared\Workspace\Workspace;
use App\Shared\Workspace\WorkspaceAdministration;
use App\Shared\Workspace\WorkspaceCreated;
use App\Shared\Workspace\WorkspaceSessions;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Empties a workspace and keeps it, for the system console and workspace:reset
 * (docs/internal/workspace-reset-plan.md): WorkspaceAdministration::reset() for its data, then,
 * in the same transaction, its permissions made again (access:sync) and the super admin role given
 * back to whoever held it. Its pending invitations stay for those super admins only. Asked, the
 * system admin's workflows on workspace_created run again, as for a new workspace.
 *
 * Run in the system session, as every WorkspaceAdministration call.
 */
final class WorkspaceReset
{
    public function __construct(
        private readonly WorkspaceAdministration $administration,
        private readonly WorkspaceSessions $sessions,
        private readonly AccessSetupInterface $accessSetup,
        private readonly WorkspaceRolesInterface $roles,
        private readonly UserManagerInterface $users,
        private readonly TransactionRunner $transactions,
        private readonly EventDispatcherInterface $events,
    ) {
    }

    /**
     * @param bool $reprovision raise workspace_created again once it is done
     *
     * @return array{super_admins: list<string>, invitations_revoked: list<string>} the emails given the
     *                                                                              role back, and those whose invitation went
     */
    public function reset(Workspace $workspace, bool $reprovision = false): array
    {
        $result = $this->transactions->run(function () use ($workspace): array {
            $admins = $this->sessions->within($workspace, fn (): array => $this->roles->assigneesOf(Permissions::SUPER_ADMIN_ROLE));
            $invitations = $this->users->invitations($workspace->id);

            // An invitation keeps its place for a super admin who keeps the role on acceptance;
            // any other would bring roles that are no more, or none at all. The role given ahead
            // of a revoked one goes with it, as the console's revoke does, unless a member holds it.
            $members = $this->users->membersOf($workspace->id);
            $kept = [];
            $revoked = [];
            foreach ($invitations as $invitation) {
                if (\in_array($invitation->email, $admins, true) && $invitation->keepAssignments) {
                    $kept[] = $invitation->email;
                } else {
                    $revoked[$invitation->id] = $invitation->email;
                }
            }
            $admins = array_values(array_filter(
                $admins,
                static fn (string $email): bool => !\in_array($email, $revoked, true) || \in_array($email, $members, true) || \in_array($email, $kept, true),
            ));

            $this->administration->reset($workspace);

            $this->sessions->within($workspace, function () use ($admins): void {
                $this->accessSetup->syncAll();
                foreach ($admins as $email) {
                    $this->roles->setRoles($email, [Permissions::SUPER_ADMIN_ROLE]);
                }
            });
            foreach ($revoked as $id => $email) {
                $this->users->revokeInvitation($workspace->id, (string) $id);
            }
            $revoked = array_values(array_unique($revoked));

            return ['super_admins' => $admins, 'invitations_revoked' => $revoked];
        });

        if ($reprovision) {
            // The system admin's workflows run on it, once the response is sent or the command done.
            $this->events->dispatch(new WorkspaceCreated($workspace));
        }

        return $result;
    }
}
