<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Event\RoleDeleted;
use App\Module\Access\Contract\Event\RoleRenamed;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Dashboard\Domain\Exception\SharingRefused;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Model\DashboardShare;
use App\Module\Dashboard\Domain\Repository\DashboardShareRepository;
use App\Module\User\Contract\UserManagerInterface;
use App\Shared\Message\Message;
use App\Shared\Workspace\CurrentWorkspace;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Whom a member shares a dashboard of their own with. The dashboard is always one that
 * PersonalDashboards::find() gave: the caller's.
 *
 * A member may not know who the others are, nor which roles there are: a colleague is named by their
 * email, and the roles offered are the member's own, all of them only for who manages the roles.
 *
 * Whoever it reaches for the first time is notified, never who saw it already: through another role, or
 * shared with twice.
 */
final readonly class DashboardSharing
{
    /** The most members and roles a dashboard is shared with. */
    public const int MAX = 50;

    public function __construct(
        private DashboardShareRepository $repository,
        private SharedDashboards $shared,
        private SharingNotice $notice,
        private WorkspaceRolesInterface $roles,
        private AccessCheckerInterface $access,
        private UserManagerInterface $users,
        private CurrentWorkspace $workspace,
        private Security $security,
    ) {
    }

    /**
     * @return list<DashboardShare>
     */
    public function of(Dashboard $dashboard): array
    {
        return $this->repository->of($dashboard->id);
    }

    /**
     * @return list<string> the roles to choose from
     */
    public function offeredRoles(): array
    {
        $roles = array_keys($this->roles->roles());

        return $this->access->canManageRoles() ? $roles : $this->shared->heldRoles($this->me(), $roles);
    }

    /**
     * @throws SharingRefused
     */
    public function withMember(Dashboard $dashboard, string $email): void
    {
        $member = $this->users->canonicalEmail($email);
        if (null === $member || !$this->users->isActiveMember($member, $this->workspace->id())) {
            throw new SharingRefused(new Message('dashboard.share_no_member', 'No member of the workspace has the email "%email%".', ['email' => $email]));
        }
        if ($member === $this->me()) {
            throw new SharingRefused(new Message('dashboard.share_yourself', 'It is yours already.'));
        }
        $this->assertRoom($dashboard);
        $this->share($dashboard, fn () => $this->repository->shareWithMember($dashboard->id, $member));
    }

    /**
     * @throws SharingRefused
     */
    public function withRole(Dashboard $dashboard, string $role): void
    {
        if (!\in_array($role, $this->offeredRoles(), true)) {
            throw new SharingRefused(new Message('dashboard.share_no_role', 'You can\'t share with the role "%role%".', ['role' => $role]));
        }
        $this->assertRoom($dashboard);
        $this->share($dashboard, fn () => $this->repository->shareWithRole($dashboard->id, $role));
    }

    public function stop(Dashboard $dashboard, string $shareId): void
    {
        $this->repository->stop($dashboard->id, $shareId);
    }

    #[AsEventListener]
    public function onRoleRenamed(RoleRenamed $event): void
    {
        $this->repository->renameRole($event->role, $event->newName);
    }

    /** A role made later with the same name is another one. */
    #[AsEventListener]
    public function onRoleDeleted(RoleDeleted $event): void
    {
        $this->repository->forgetRole($event->role);
    }

    /**
     * @param \Closure(): void $share
     */
    private function share(Dashboard $dashboard, \Closure $share): void
    {
        $before = $this->reached($dashboard);
        $share();
        $this->notice->send($dashboard, $this->me(), array_values(array_diff($this->reached($dashboard), $before, [$this->me()])));
    }

    /**
     * @return list<string> the emails of whom it is shared with, one by one or through a role: the
     *                      counterpart of SharedDashboards::heldRoles()
     */
    private function reached(Dashboard $dashboard): array
    {
        $emails = [];
        foreach ($this->of($dashboard) as $share) {
            if (null !== $share->email) {
                $emails[] = $share->email;
            }
            foreach (null === $share->role ? [] : [$share->role, ...$this->roles->rolesContaining($share->role)] as $role) {
                array_push($emails, ...$this->roles->assigneesOf($role));
            }
        }

        return array_values(array_unique($emails));
    }

    /**
     * @throws SharingRefused
     */
    private function assertRoom(Dashboard $dashboard): void
    {
        if (\count($this->of($dashboard)) >= self::MAX) {
            throw new SharingRefused(new Message('dashboard.share_max', 'It is shared with %max% members and roles, the most there can be.', ['max' => self::MAX]));
        }
    }

    private function me(): string
    {
        return $this->security->getUser()?->getUserIdentifier() ?? '';
    }
}
