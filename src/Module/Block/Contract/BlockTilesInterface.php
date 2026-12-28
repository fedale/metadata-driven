<?php

declare(strict_types=1);

namespace App\Module\Block\Contract;

use App\Module\Block\Contract\Dto\BlockTile;

/**
 * Port implemented by Dashboard: the tiles the blocks of a workspace may show. A tile has no name of
 * its own: its label, as written, is what a block calls it, the first of those of the same label.
 */
interface BlockTilesInterface
{
    /**
     * Every one there is, whoever may see it, for the admin who writes a block.
     *
     * @return array<string, array{label: string, tiles: list<string>}> by dashboard, its label and those of its tiles
     */
    public function all(): array;

    /**
     * Null when there is none, or whoever is signed in may not open the dashboard or read what the
     * tile is about: which of these is not told.
     */
    public function find(string $dashboard, string $tile): ?BlockTile;
}
