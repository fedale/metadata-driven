<?php

declare(strict_types=1);

namespace App\Module\Block\Application;

use App\Module\Block\Contract\Dto\PageContext;
use App\Module\Block\Domain\Model\Area;
use App\Module\Block\Domain\Model\Region;

/**
 * The blocks of a region of the page, in the order of its layout, for whoever is signed in.
 */
final readonly class Regions
{
    public function __construct(
        private Blocks $blocks,
        private Layouts $layouts,
        private WorkspaceBlocks $own,
    ) {
    }

    /**
     * @return list<MenuBlock|TextBlock|TileBlock|null> null in the place of what the page adds, in the sidebar only
     */
    public function blocks(Region $region, PageContext $page): array
    {
        $blocks = [];
        foreach ($this->layouts->of($region, Area::of($page)) as $name) {
            if (Layouts::PAGE === $name) {
                $blocks[] = null;
            } elseif (null !== $block = $this->blocks->show($name, $page) ?? $this->own->show($name, $page, $region->hasRoom())) {
                $blocks[] = $block;
            }
        }

        return $blocks;
    }
}
