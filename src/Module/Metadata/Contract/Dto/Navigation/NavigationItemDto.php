<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract\Dto\Navigation;

final readonly class NavigationItemDto
{
    public function __construct(
        public string $id,
        public NavigationItemKind $kind,
        /** The id of the object, form or view it opens: a rename doesn't move it. */
        public string $targetId,
    ) {
    }
}
