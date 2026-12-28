<?php

declare(strict_types=1);

namespace App\Module\Block\UI\Twig;

use App\Module\Block\Application\MenuBlock;
use App\Module\Block\Application\Regions;
use App\Module\Block\Application\TextBlock;
use App\Module\Block\Application\TileBlock;
use App\Module\Block\Domain\Model\Region;
use Twig\Attribute\AsTwigFunction;

/**
 * The blocks of a region, for the layout to show (templates/base.html.twig, base_sidebar.html.twig).
 */
final readonly class BlockRegions
{
    public function __construct(
        private Regions $regions,
        private CurrentPage $page,
    ) {
    }

    /**
     * @return list<MenuBlock|TextBlock|TileBlock|null> null in the place of what the page adds, in the sidebar only
     */
    #[AsTwigFunction('region_blocks')]
    public function blocks(string $region): array
    {
        return $this->regions->blocks(Region::from($region), $this->page->context());
    }
}
