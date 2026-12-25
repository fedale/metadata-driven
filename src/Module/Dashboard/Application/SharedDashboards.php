<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Model\DashboardDefinition;
use App\Module\Dashboard\Domain\Model\ReceivedDashboard;
use App\Module\Dashboard\Domain\Repository\DashboardShareRepository;
use App\Module\User\Contract\UserManagerInterface;
use App\Shared\Workspace\CurrentWorkspace;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * The dashboards other members share with whoever is signed in: to open, never to change, each tile
 * read with the rights of who looks at it, as any other. It takes no permission of the reader; its
 * owner's (dashboards.personal) taken away, it waits for its return, for the readers too.
 *
 * The roles are those assigned to the reader, and those they contain. Being a super admin is not
 * holding them all here: what a member shares with their team is not for the administrators.
 */
final readonly class SharedDashboards
{
    public function __construct(
        private DashboardShareRepository $repository,
        private WorkspaceRolesInterface $roles,
        private AccessCheckerInterface $access,
        private UserManagerInterface $users,
        private CurrentWorkspace $workspace,
        private Security $security,
    ) {
    }

    /**
     * @return array<string, DashboardDefinition> by id, sorted on their label
     */
    public function all(): array
    {
        $dashboards = [];
        foreach ($this->received() as $received) {
            $dashboards[$received->dashboard->id] = DashboardYaml::saved($received->dashboard);
        }
        uasort($dashboards, static fn (DashboardDefinition $a, DashboardDefinition $b): int => strcasecmp($a->label, $b->label));

        return $dashboards;
    }

    /** Null when there is none, or it is not shared with the reader: which of the two is not told. */
    public function find(string $id): ?Dashboard
    {
        return array_find($this->received(), static fn (ReceivedDashboard $received): bool => $id === $received->dashboard->id)?->dashboard;
    }

    /**
     * @return array<string, string> the name of who made each, by the dashboard's id
     */
    public function owners(): array
    {
        $received = $this->received();
        $names = [];
        foreach ([] === $received ? [] : $this->users->members($this->workspace->id()) as $member) {
            $names[$member->email] = $member->displayName;
        }
        $owners = [];
        foreach ($received as $one) {
            $owners[$one->dashboard->id] = $names[$one->owner] ?? $one->owner;
        }

        return $owners;
    }

    /**
     * @param list<string> $among
     *
     * @return list<string> those of the roles the member holds, assigned to them or contained in one that is
     */
    public function heldRoles(string $email, array $among): array
    {
        $assigned = [] === $among ? [] : $this->roles->rolesOf($email);

        return array_values(array_filter($among, fn (string $role): bool => [] !== array_intersect($assigned, [$role, ...$this->roles->rolesContaining($role)])));
    }

    /**
     * @return list<ReceivedDashboard>
     */
    private function received(): array
    {
        $email = $this->security->getUser()?->getUserIdentifier();
        if (null === $email) {
            return [];
        }

        return array_values(array_filter(
            $this->repository->receivedBy($email, $this->heldRoles($email, $this->repository->roles())),
            fn (ReceivedDashboard $received): bool => $this->access->userHolds($received->owner, Permissions::PERSONAL_DASHBOARDS),
        ));
    }
}
