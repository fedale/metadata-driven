<?php

declare(strict_types=1);

namespace App\Module\Block\Contract\Dto;

/**
 * The page a block is shown on, for it to mark where one is.
 */
final readonly class PageContext
{
    /**
     * @param array<string, string> $parameters the route's
     * @param array<string, string> $query      the address's
     */
    public function __construct(
        public string $route,
        public array $parameters = [],
        public array $query = [],
    ) {
    }

    public function is(string ...$routes): bool
    {
        return \in_array($this->route, $routes, true);
    }

    /** Whether the route's name starts with one of the prefixes. */
    public function isUnder(string ...$prefixes): bool
    {
        return array_any($prefixes, fn (string $prefix): bool => str_starts_with($this->route, $prefix));
    }
}
