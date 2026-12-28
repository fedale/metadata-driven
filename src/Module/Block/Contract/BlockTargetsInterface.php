<?php

declare(strict_types=1);

namespace App\Module\Block\Contract;

use App\Module\Block\Contract\Dto\MenuItem;
use App\Module\Block\Contract\Dto\PageContext;

/**
 * Port implemented by a module whose pages the items of a workspace's own menus may open
 * (docs/architecture.md, "Blocks"). Several may have pages of the same kind.
 *
 * Implementations are tagged "app.block_targets" automatically (config/services.yaml).
 */
interface BlockTargetsInterface
{
    /**
     * Every one there is, whoever may open it, for the admin who writes a menu.
     *
     * @return array<string, string> name => label
     */
    public function names(TargetKind $kind): array;

    /**
     * The links to those named that whoever is signed in may open; the others, and those that no
     * longer exist, are left out.
     *
     * @param list<string> $names
     *
     * @return array<string, MenuItem> by name
     */
    public function links(TargetKind $kind, array $names, PageContext $page): array;
}
