<?php

declare(strict_types=1);

namespace App\Module\Block\Application;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Block\Contract\BlockProviderInterface;
use App\Module\Block\Contract\Dto\Current;
use App\Module\Block\Contract\Dto\MenuItem;
use App\Module\Block\Contract\Dto\PageContext;
use App\Module\Block\Contract\MenuExtensionInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The blocks of a region of the page, in the order of its layout, for whoever is signed in.
 */
final readonly class Regions
{
    /** In a layout, the place of what the page itself adds. */
    public const string PAGE = 'page';

    /** The layout of each region. What the page adds comes first: it has no other links to it. */
    public const array STANDARD = [
        'sidebar' => [self::PAGE, 'records', 'manage'],
    ];

    /**
     * @param iterable<BlockProviderInterface> $providers
     * @param iterable<MenuExtensionInterface> $extensions
     * @param array<string, list<string>>      $layouts    the names of the blocks, by region
     */
    public function __construct(
        #[AutowireIterator('app.block')]
        private iterable $providers,
        #[AutowireIterator('app.menu_extension')]
        private iterable $extensions,
        private AccessCheckerInterface $access,
        private array $layouts = self::STANDARD,
    ) {
    }

    /**
     * @return list<MenuBlock|null> null in the place of what the page adds
     */
    public function blocks(string $region, PageContext $page): array
    {
        $layout = $this->layouts[$region] ?? throw new \InvalidArgumentException(\sprintf('There is no region "%s".', $region));
        $providers = [];
        foreach ($this->providers as $provider) {
            $providers[$provider->info()->name] = $provider;
        }

        $blocks = [];
        foreach ($layout as $name) {
            if (self::PAGE === $name) {
                $blocks[] = null;
            } elseif (isset($providers[$name]) && null !== $block = $this->block($providers[$name], $page)) {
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
            if (null !== $item->route || [] !== $children) {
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
