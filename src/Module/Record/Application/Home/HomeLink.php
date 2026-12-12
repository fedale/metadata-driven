<?php

declare(strict_types=1);

namespace App\Module\Record\Application\Home;

use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemKind;

final readonly class HomeLink
{
    /**
     * @param array<string, string> $parameters the route's
     */
    public function __construct(
        public NavigationItemKind $kind,
        public string $label,
        public string $route,
        public array $parameters,
        /** An object's: how many records it holds; null for a view or a form. */
        public ?int $count = null,
    ) {
    }
}
