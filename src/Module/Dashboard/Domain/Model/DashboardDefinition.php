<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Domain\Model;

/**
 * What a dashboard's YAML says: its title, who sees it, its tiles and the filters they share.
 */
final readonly class DashboardDefinition
{
    /**
     * @param list<string>|null    $roles   the roles that see it; null for every member of the workspace
     * @param list<TileDefinition> $tiles
     * @param list<PageFilter>     $filters common to the tiles
     */
    public function __construct(
        public string $label,
        public ?string $description,
        public ?array $roles,
        public array $tiles,
        public array $filters = [],
    ) {
    }

    /**
     * A tile by its place, from 1: what its address names.
     */
    public function tile(int $number): ?TileDefinition
    {
        return $this->tiles[$number - 1] ?? null;
    }
}
