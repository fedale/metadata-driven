<?php

declare(strict_types=1);

namespace App\Module\Block\Application;

use App\Module\Block\Contract\Dto\BlockInfo;
use App\Module\Block\Contract\Dto\MenuItem;

/**
 * A menu as its reader sees it: only the items they may, at least one.
 */
final readonly class MenuBlock
{
    /**
     * @param list<MenuItem> $items
     */
    public function __construct(
        public BlockInfo $info,
        public array $items,
        /** Whether the page shown is one it leads to. */
        public bool $current,
    ) {
    }
}
