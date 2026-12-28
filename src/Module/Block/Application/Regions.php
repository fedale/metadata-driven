<?php

declare(strict_types=1);

namespace App\Module\Block\Application;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Block\Contract\BlockProviderInterface;
use App\Module\Block\Contract\Dto\Current;
use App\Module\Block\Contract\Dto\MenuItem;
use App\Module\Block\Contract\Dto\PageContext;
use App\Module\Block\Contract\MenuExtensionInterface;
use App\Module\Block\Domain\Model\Area;
use App\Module\Block\Domain\Model\Region;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The blocks of a region of the page, in the order of its layout, for whoever is signed in.
 */
final readonly class Regions
{
    /**
     * @param iterable<MenuExtensionInterface> $extensions
     */
    public function __construct(
        private Blocks $blocks,
        private Layouts $layouts,
        private WorkspaceBlocks $own,
        #[AutowireIterator('app.menu_extension')]
        private iterable $extensions,
        private AccessCheckerInterface $access,
    ) {
    }

    /**
     * @return list<MenuBlock|TextBlock|null> null in the place of what the page adds, in the sidebar only
     */
    public function blocks(Region $region, PageContext $page): array
    {
        $providers = $this->blocks->all();
        $blocks = [];
        foreach ($this->layouts->of($region, Area::of($page)) as $name) {
            if (Layouts::PAGE === $name) {
                $blocks[] = null;
            } elseif (null !== $block = isset($providers[$name]) ? $this->block($providers[$name], $page) : $this->own->show($name, $page)) {
                $blocks[] = $block;
            }
        }

        return $blocks;
    }

    private function block(BlockProviderInterface $provider, PageContext $page): ?MenuBlock
    {
        $info = $provider->info();
        $items = $provider->items($page);
        foreach ($this->extensions as $extension) {
            if ($info->name === $extension->extends()) {
                $items = [...$items, ...$extension->items($page)];
            }
        }
        $visible = $this->visible($items);

        return [] === $visible ? null : new MenuBlock($info, $visible, self::isCurrent($items));
    }

    /**
     * @param list<MenuItem> $items
     *
     * @return list<MenuItem>
     */
    private function visible(array $items): array
    {
        $visible = [];
        foreach ($items as $item) {
            if ([] !== $item->visibleTo && !array_any($item->visibleTo, $this->access->holds(...))) {
                continue;
            }
            $children = $this->visible($item->children);
            // A group with nothing left in it leads nowhere.
            if ($item->isLink() || [] !== $children) {
                $visible[] = $item->withChildren($children);
            }
        }

        return $visible;
    }

    /**
     * @param list<MenuItem> $items
     */
    private static function isCurrent(array $items): bool
    {
        return array_any($items, static fn (MenuItem $item): bool => Current::No !== $item->current || self::isCurrent($item->children));
    }
}
