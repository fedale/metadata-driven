<?php

declare(strict_types=1);

namespace App\Module\Block\Application;

use App\Module\Block\Domain\Model\Area;
use App\Module\Block\Domain\Model\Region;
use App\Module\Block\Domain\Repository\LayoutRepository;

/**
 * Which blocks go in each region, for each area: what the workspace chose, else the standard. Whether
 * the user may change them is their caller's to check (admin.metadata).
 */
final readonly class Layouts
{
    /** In the sidebar, the place of what the page itself adds. It may be moved, never left out. */
    public const string PAGE = 'page';

    /** Those of a workspace that chose none. What the page adds comes first: it has no other links to it. */
    private const array STANDARD = [
        Region::Header->value => ['shortcuts'],
        Region::Sidebar->value => [self::PAGE, 'records', 'manage'],
    ];

    public function __construct(
        private LayoutRepository $chosen,
    ) {
    }

    /**
     * @return list<string> the names of the built-in blocks, the ids of the workspace's own, some of which may no longer exist
     */
    public function of(Region $region, Area $area): array
    {
        $blocks = $this->chosen->find($region, $area) ?? $this->chosen->find($region, Area::Every) ?? self::STANDARD[$region->value] ?? [];

        return self::withPage($region, $blocks);
    }

    /** Whether the area has a layout of its own for the region. */
    public function isChosen(Region $region, Area $area): bool
    {
        return null !== $this->chosen->find($region, $area);
    }

    /** At the end of the region, if it isn't in it already. */
    public function place(Region $region, Area $area, string $block): void
    {
        $blocks = $this->of($region, $area);
        if (!\in_array($block, $blocks, true)) {
            $this->save($region, $area, [...$blocks, $block]);
        }
    }

    public function remove(Region $region, Area $area, string $block): void
    {
        $this->save($region, $area, array_values(array_diff($this->of($region, $area), [$block])));
    }

    /**
     * Where a block is. An area with no layout of its own shows every page's: said once.
     *
     * @return list<array{area: string, region: string}>
     */
    public function placesOf(string $block): array
    {
        $places = [];
        foreach (Area::cases() as $area) {
            foreach (Region::cases() as $region) {
                if ((Area::Every === $area || $this->isChosen($region, $area)) && \in_array($block, $this->of($region, $area), true)) {
                    $places[] = ['area' => $area->value, 'region' => $region->value];
                }
            }
        }

        return $places;
    }

    /** From every region of every area that chose it. */
    public function removeEverywhere(string $block): void
    {
        foreach (Region::cases() as $region) {
            foreach (Area::cases() as $area) {
                if (\in_array($block, $this->chosen->find($region, $area) ?? [], true)) {
                    $this->remove($region, $area, $block);
                }
            }
        }
    }

    /**
     * One place up (-1) or down (1).
     */
    public function move(Region $region, Area $area, string $block, int $by): void
    {
        $blocks = $this->of($region, $area);
        $from = array_search($block, $blocks, true);
        if (false === $from || !isset($blocks[$from + $by])) {
            return;
        }
        [$blocks[$from], $blocks[$from + $by]] = [$blocks[$from + $by], $blocks[$from]];
        $this->save($region, $area, array_values($blocks));
    }

    /** Back to every page's, or to the standard for every page's own. */
    public function forget(Region $region, Area $area): void
    {
        $this->chosen->delete($region, $area);
    }

    /** Every region of every area back to the standard. */
    public function forgetAll(): void
    {
        $this->chosen->deleteAll();
    }

    /**
     * @param list<string> $blocks
     */
    private function save(Region $region, Area $area, array $blocks): void
    {
        $this->chosen->save($region, $area, self::withPage($region, $blocks));
    }

    /**
     * @param list<string> $blocks
     *
     * @return list<string>
     */
    private static function withPage(Region $region, array $blocks): array
    {
        if (Region::Sidebar !== $region) {
            return array_values(array_diff($blocks, [self::PAGE]));
        }

        return \in_array(self::PAGE, $blocks, true) ? $blocks : [self::PAGE, ...$blocks];
    }
}
