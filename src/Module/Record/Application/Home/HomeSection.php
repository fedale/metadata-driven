<?php

declare(strict_types=1);

namespace App\Module\Record\Application\Home;

final readonly class HomeSection
{
    /**
     * @param list<HomeLink> $links
     */
    public function __construct(
        /** Null for the objects and forms in no section. */
        public ?string $label,
        public array $links,
    ) {
    }
}
