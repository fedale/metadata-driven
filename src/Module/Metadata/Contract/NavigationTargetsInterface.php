<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract;

use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemKind;

/**
 * Port implemented by a module whose pages a section of the navigation may list (the dashboards):
 * what there is to open, for WorkspaceNavigationInterface to check an item against. The row it
 * points at is referenced by core.metadata_navigation_item, so that a deletion takes the item away.
 *
 * Implementations are tagged "app.navigation_targets" automatically (config/services.yaml).
 */
interface NavigationTargetsInterface
{
    /** The kind of item that opens them: one module each. */
    public function kind(): NavigationItemKind;

    /**
     * @return array<string, string> the workspace's, id => name
     */
    public function names(): array;
}
