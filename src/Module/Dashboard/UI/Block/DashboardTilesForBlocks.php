<?php

declare(strict_types=1);

namespace App\Module\Dashboard\UI\Block;

use App\Module\Block\Contract\BlockTilesInterface;
use App\Module\Block\Contract\Dto\BlockTile;
use App\Module\Dashboard\Application\Dashboards;
use App\Module\Dashboard\Application\DashboardTiles;
use App\Module\Dashboard\Domain\Model\TileDefinition;
use App\Module\Dashboard\Domain\Repository\DashboardRepository;

/**
 * The tiles of the workspace's dashboards, for its blocks: each for whoever may open the dashboard and
 * read the records it is about. Not those of the members' own.
 */
final readonly class DashboardTilesForBlocks implements BlockTilesInterface
{
    public function __construct(
        private DashboardRepository $repository,
        private Dashboards $dashboards,
        private DashboardTiles $tiles,
    ) {
    }

    public function all(): array
    {
        $all = [];
        foreach ($this->repository->all() as $dashboard) {
            $definition = $this->dashboards->definition($dashboard);
            $all[$dashboard->name] = [
                'label' => $definition->label,
                'tiles' => array_values(array_unique(array_map(static fn (TileDefinition $tile): string => $tile->label, $definition->tiles))),
            ];
        }

        return $all;
    }

    public function find(string $dashboard, string $tile): ?BlockTile
    {
        $found = $this->repository->find($dashboard);
        $shown = null === $found ? null : $this->dashboards->open($dashboard);
        if (null === $found || null === $shown) {
            return null;
        }
        // Its label as written, not as the reader's language has it.
        $index = array_find_key($this->dashboards->definition($found)->tiles, static fn (TileDefinition $one): bool => $tile === $one->label);
        if (null === $index || !$this->tiles->isReadable($shown->tiles[$index])) {
            return null;
        }

        return new BlockTile($shown->tiles[$index]->label, $shown->tiles[$index]->type->value, 'dashboard_tile', ['name' => $dashboard, 'number' => $index + 1]);
    }
}
