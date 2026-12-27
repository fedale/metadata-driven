<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract\Dto;

/**
 * An option of a cell renderer, as an editor offers it; whether a value is right is told by
 * GridRendererCatalogInterface::optionErrors() only.
 */
final readonly class GridRendererOption
{
    /**
     * @param 'integer'|'text'|'by_value' $kind    by_value: one of the choices for each value of the field
     * @param int|string|null             $default what the renderer takes without it
     * @param int|null                    $max     the largest integer
     * @param list<string>                $choices for by_value, the first the one of a value left out
     */
    public function __construct(
        public string $name,
        public string $kind,
        public int|string|null $default = null,
        public ?int $max = null,
        public array $choices = [],
    ) {
    }
}
