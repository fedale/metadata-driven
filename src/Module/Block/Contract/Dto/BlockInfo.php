<?php

declare(strict_types=1);

namespace App\Module\Block\Contract\Dto;

/**
 * What a block is, whatever it holds for a reader.
 */
final readonly class BlockInfo
{
    public function __construct(
        /** Unique among the blocks: a layout places it by this name. */
        public string $name,
        /** In the reader's language: what a screen reader calls it, and its title when it folds. */
        public string $label,
        /** Folded under its label, but on the pages it leads to. */
        public bool $folds = false,
        /** Next to its label, when it folds: as MenuItem's. */
        public ?string $icon = null,
        /** Its label is written over it, in the sidebar, when it doesn't fold. */
        public bool $titled = false,
    ) {
    }
}
