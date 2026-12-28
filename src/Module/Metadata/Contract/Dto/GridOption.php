<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract\Dto;

/**
 * An option of a whole grid ("options: { show_export: false }"), as an editor offers it; whether a
 * value is right is told by GridOptionCatalogInterface::errors() only.
 */
final readonly class GridOption
{
    /**
     * @param string                                             $group   of the options alike, by name
     * @param string                                             $label   in the user's language, as the help and the choices' labels
     * @param 'choice'|'integer'|'numbers'|'names'|'texts'       $kind    names: several of the choices; texts: one per language
     * @param list<array{value: int|string|bool, label: string}> $choices the languages, for texts
     * @param int|null                                           $max     the largest integer, or the longest text
     */
    public function __construct(
        public string $name,
        public string $group,
        public string $label,
        public ?string $help,
        public string $kind,
        public array $choices = [],
        public ?int $min = null,
        public ?int $max = null,
    ) {
    }
}
