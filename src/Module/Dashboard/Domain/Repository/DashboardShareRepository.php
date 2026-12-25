<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Domain\Repository;

use App\Module\Dashboard\Domain\Model\DashboardShare;
use App\Module\Dashboard\Domain\Model\ReceivedDashboard;

/**
 * Whom the members' own dashboards of the current workspace are shared with.
 */
interface DashboardShareRepository
{
    /**
     * @return list<DashboardShare> the members by email, then the roles by name
     */
    public function of(string $dashboardId): array;

    /** Nothing changes when it is shared with them already. */
    public function shareWithMember(string $dashboardId, string $email): void;

    /** Nothing changes when it is shared with it already. */
    public function shareWithRole(string $dashboardId, string $role): void;

    public function stop(string $dashboardId, string $shareId): void;

    /**
     * @return list<string> the roles any dashboard is shared with
     */
    public function roles(): array;

    /**
     * What the others share with a member, or with one of the roles; nothing for whoever is no member.
     *
     * @param list<string> $roles
     *
     * @return list<ReceivedDashboard>
     */
    public function receivedBy(string $email, array $roles): array;

    public function renameRole(string $role, string $newName): void;

    public function forgetRole(string $role): void;
}
