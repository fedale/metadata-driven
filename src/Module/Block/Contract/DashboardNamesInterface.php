<?php

declare(strict_types=1);

namespace App\Module\Block\Contract;

/**
 * What Dashboard tells the blocks that name its dashboards and tiles, for them to follow.
 */
interface DashboardNamesInterface
{
    /**
     * Called in the transaction that writes the dashboard, once it is written.
     *
     * @param array<string, string> $tiles the tiles that changed label alone: old => new
     */
    public function dashboardChanged(string $oldName, string $newName, array $tiles): void;
}
