<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Block;

use App\Module\Block\Domain\Model\Area;
use App\Module\Block\Domain\Model\Region;
use App\Module\Block\Domain\Repository\LayoutRepository;

/**
 * The layouts of a workspace, in memory.
 */
final class ChosenLayouts implements LayoutRepository
{
    /** @var array<string, list<string>> */
    private array $layouts = [];

    public function find(Region $region, Area $area): ?array
    {
        return $this->layouts[$region->value.$area->value] ?? null;
    }

    public function save(Region $region, Area $area, array $blocks): void
    {
        $this->layouts[$region->value.$area->value] = $blocks;
    }

    public function delete(Region $region, Area $area): void
    {
        unset($this->layouts[$region->value.$area->value]);
    }

    public function deleteAll(): void
    {
        $this->layouts = [];
    }
}
