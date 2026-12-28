<?php

declare(strict_types=1);

namespace App\Module\Block\Application;

use App\Module\Block\Contract\Dto\BlockInfo;
use App\Module\Block\Contract\Dto\BlockTile;

/**
 * A tile of a dashboard, for a reader who may see it: its content comes apart, once it is in view.
 */
final readonly class TileBlock
{
    public function __construct(
        public BlockInfo $info,
        public BlockTile $tile,
    ) {
    }
}
