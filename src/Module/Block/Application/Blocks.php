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
 * The built-in blocks, wherever they are placed, if they are, and what each reader sees of them.
 */
final readonly class Blocks
{
    /**
     * @param iterable<BlockProviderInterface> $providers
     * @param iterable<MenuExtensionInterface> $extensions
     */
    public function __construct(
        #[AutowireIterator('app.block')]
        private iterable $providers,
        #[AutowireIterator('app.menu_extension')]
        private iterable $extensions,
        private AccessCheckerInterface $access,
    ) {
    }

    /**
     * @return array<string, BlockProviderInterface> by name
     */
    public function all(): array
    {
        $blocks = [];
        foreach ($this->providers as $provider) {
            $blocks[$provider->info()->name] = $provider;
        }

        return $blocks;
    }

    /**
     * Null when there is none of that name, or no link in it for whoever is signed in.
     */
    public function show(string $name, PageContext $page): ?MenuBlock
    {
        $provider = $this->all()[$name] ?? null;
        if (null === $provider) {
            return null;
        }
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
