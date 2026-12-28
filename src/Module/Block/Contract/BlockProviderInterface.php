<?php

declare(strict_types=1);

namespace App\Module\Block\Contract;

use App\Module\Block\Contract\Dto\BlockInfo;
use App\Module\Block\Contract\Dto\MenuItem;
use App\Module\Block\Contract\Dto\PageContext;

/**
 * Port implemented by a module that has a block of its own to show around the pages: a menu
 * (docs/architecture.md, "Blocks").
 *
 * Implementations are tagged "app.block" automatically (config/services.yaml).
 */
interface BlockProviderInterface
{
    public function info(): BlockInfo;

    /**
     * The items in their order, every one: those the reader may not see (MenuItem::$visibleTo) are
     * left out by the caller, and the block with them once none is left.
     *
     * @return list<MenuItem>
     */
    public function items(PageContext $page): array;
}
