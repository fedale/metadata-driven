<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract\Dto\Navigation;

use App\Module\Metadata\Contract\Dto\TranslationKey;

final readonly class NavigationSectionDto
{
    /**
     * @param list<NavigationItemDto> $items in their order
     */
    public function __construct(
        public string $id,
        /** Unique in the workspace; its label's translations go under navigation.<name>. */
        public string $name,
        public string $label,
        public array $items,
    ) {
    }

    public function translationKey(): string
    {
        return TranslationKey::navigation($this->name);
    }
}
