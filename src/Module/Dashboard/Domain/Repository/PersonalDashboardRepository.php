<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Domain\Repository;

use App\Module\Dashboard\Domain\Model\Dashboard;

/**
 * The dashboards the members of the current workspace made for themselves, each found by its
 * owner's email only.
 */
interface PersonalDashboardRepository
{
    /**
     * @return list<Dashboard> the oldest first; none for whoever is no member
     */
    public function ownedBy(string $email): array;

    public function find(string $email, string $id): ?Dashboard;

    /**
     * Every member's, for what must follow a change of the model: never to be shown.
     *
     * @return list<Dashboard>
     */
    public function all(): array;

    /**
     * @throws \LogicException the owner is no member of the workspace
     */
    public function add(string $email, Dashboard $dashboard): void;

    public function save(Dashboard $dashboard): void;

    public function delete(string $email, string $id): void;
}
