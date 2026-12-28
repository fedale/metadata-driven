<?php

declare(strict_types=1);

namespace App\Module\Block\Contract\Dto;

/**
 * A tile of a dashboard for a block to show: its title, and the page that has its content alone, in a
 * Turbo Frame of the id the request names.
 */
final readonly class BlockTile
{
    /**
     * @param string                    $kind       what it draws, for the style ("number", "bar"…)
     * @param array<string, string|int> $parameters the route's
     */
    public function __construct(
        public string $label,
        public string $kind,
        public string $route,
        public array $parameters,
    ) {
    }
}
