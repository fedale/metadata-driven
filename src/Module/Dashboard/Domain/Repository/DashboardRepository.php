<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Domain\Repository;

use App\Module\Dashboard\Domain\Model\Dashboard;

/**
 * The dashboards of the current workspace.
 */
interface DashboardRepository
{
    /**
     * @return list<Dashboard> by name
     */
    public function all(): array;

    public function find(string $name): ?Dashboard;

    public function save(Dashboard $dashboard): void;

    public function delete(string $name): void;
}
