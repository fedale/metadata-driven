<?php

declare(strict_types=1);

namespace App\Module\Block\Domain\Repository;

use App\Module\Block\Domain\Model\Area;
use App\Module\Block\Domain\Model\Region;

/**
 * The layouts the current workspace chose: the names of the blocks of a region, in their order.
 */
interface LayoutRepository
{
    /**
     * @return list<string>|null null when the workspace chose none; an empty list is a choice
     */
    public function find(Region $region, Area $area): ?array;

    /**
     * @param list<string> $blocks
     */
    public function save(Region $region, Area $area, array $blocks): void;

    public function delete(Region $region, Area $area): void;

    public function deleteAll(): void;
}
