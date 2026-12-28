<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Block;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Block\Application\MenuBlock;
use App\Module\Block\Application\Regions;
use App\Module\Block\Contract\BlockProviderInterface;
use App\Module\Block\Contract\Dto\BlockInfo;
use App\Module\Block\Contract\Dto\Current;
use App\Module\Block\Contract\Dto\MenuItem;
use App\Module\Block\Contract\Dto\PageContext;
use App\Module\Block\Contract\MenuExtensionInterface;
use PHPUnit\Framework\TestCase;

final class RegionsTest extends TestCase
{
    public function testFollowsTheLayoutWithThePagesOwnPlace(): void
    {
        $regions = $this->regions(['b', 'page', 'a', 'unknown'], [self::block('a', [new MenuItem('A', 'a')]), self::block('b', [new MenuItem('B', 'b')])]);

        self::assertSame(['b', null, 'a'], array_map(static fn (?MenuBlock $block): ?string => $block?->info->name, $regions->blocks('sidebar', new PageContext('home'))));
    }

    public function testAnItemShowsToWhoeverHoldsOneOfItsRolesOrPermissions(): void
    {
        $regions = $this->regions(['a'], [self::block('a', [
            new MenuItem('Everyone', 'x'),
            new MenuItem('One of them', 'x', visibleTo: ['ROLE_SALES', 'admin.members']),
            new MenuItem('Neither', 'x', visibleTo: ['ROLE_OTHER']),
            new MenuItem('Group', children: [new MenuItem('Hidden', 'x', visibleTo: ['ROLE_OTHER']), new MenuItem('Shown', 'x')]),
            new MenuItem('Empty group', children: [new MenuItem('Hidden', 'x', visibleTo: ['ROLE_OTHER'])]),
        ])], holding: ['admin.members']);

        $block = $regions->blocks('sidebar', new PageContext('home'))[0];
        self::assertNotNull($block);
        self::assertSame(['Everyone', 'One of them', 'Group'], self::labels($block->items));
        self::assertSame(['Shown'], self::labels($block->items[2]->children));
    }

    public function testABlockWithNothingToShowIsLeftOut(): void
    {
        $regions = $this->regions(['a'], [self::block('a', [new MenuItem('Hidden', 'x', visibleTo: ['ROLE_OTHER'])])]);

        self::assertSame([], $regions->blocks('sidebar', new PageContext('home')));
    }

    public function testAModuleExtendsTheMenuOfAnother(): void
    {
        $extension = new class implements MenuExtensionInterface {
            public function extends(): string
            {
                return 'a';
            }

            public function items(PageContext $page): array
            {
                return [new MenuItem('Added', 'added', current: Current::when(false, $page->is('added')))];
            }
        };
        $regions = $this->regions(['a', 'b'], [self::block('a', [new MenuItem('A', 'a')]), self::block('b', [new MenuItem('B', 'b')])], [$extension]);

        [$a, $b] = $regions->blocks('sidebar', new PageContext('added'));
        self::assertNotNull($a);
        self::assertNotNull($b);
        self::assertSame(['A', 'Added'], self::labels($a->items));
        self::assertTrue($a->current);
        self::assertSame(['B'], self::labels($b->items));
        self::assertFalse($b->current);
    }

    public function testThereIsNoOtherRegion(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->regions([], [])->blocks('attic', new PageContext('home'));
    }

    /**
     * @param list<string>                 $layout
     * @param list<BlockProviderInterface> $providers
     * @param list<MenuExtensionInterface> $extensions
     * @param list<string>                 $holding
     */
    private function regions(array $layout, array $providers, array $extensions = [], array $holding = []): Regions
    {
        $access = $this->createStub(AccessCheckerInterface::class);
        $access->method('holds')->willReturnCallback(static fn (string $item): bool => \in_array($item, $holding, true));

        return new Regions($providers, $extensions, $access, ['sidebar' => $layout]);
    }

    /**
     * @param list<MenuItem> $items
     */
    private static function block(string $name, array $items): BlockProviderInterface
    {
        return new class($name, $items) implements BlockProviderInterface {
            /**
             * @param list<MenuItem> $items
             */
            public function __construct(private readonly string $name, private readonly array $items)
            {
            }

            public function info(): BlockInfo
            {
                return new BlockInfo($this->name, ucfirst($this->name));
            }

            public function items(PageContext $page): array
            {
                return $this->items;
            }
        };
    }

    /**
     * @param list<MenuItem> $items
     *
     * @return list<string>
     */
    private static function labels(array $items): array
    {
        return array_map(static fn (MenuItem $item): string => $item->label, $items);
    }
}
