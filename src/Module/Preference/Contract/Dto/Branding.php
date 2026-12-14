<?php

declare(strict_types=1);

namespace App\Module\Preference\Contract\Dto;

use App\Module\Preference\Contract\BrandingFile;
use App\Module\Preference\Contract\HeaderHeight;
use App\Module\Preference\Contract\LayoutWidth;
use App\Module\Preference\Contract\PageStyle;

/**
 * A workspace's branding: its style (palette and typeface), its colour, its files (the name each is
 * stored under, <hash>.<ext>), its public note (Markdown) and its layout (the pages' width, the
 * header's height, from how many objects or forms the Records pages show a search box). Everything
 * null: none, the application's own look.
 */
final readonly class Branding
{
    /** From how many objects (or forms) a Records page shows its search box, when none is chosen. */
    public const int DEFAULT_SEARCH_THRESHOLD = 20;
    public const int MAX_SEARCH_THRESHOLD = 1000;

    /**
     * @param array<string, string> $files a BrandingFile's value => its stored name
     */
    public function __construct(
        /** #rrggbb, lower case. */
        public ?string $color = null,
        public array $files = [],
        public ?string $note = null,
        /** Null: the standard width. */
        public ?LayoutWidth $layoutWidth = null,
        /** Null: the standard height. */
        public ?HeaderHeight $headerHeight = null,
        /** Null: DEFAULT_SEARCH_THRESHOLD. */
        public ?int $searchThreshold = null,
        /** Null: the standard style. */
        public ?PageStyle $style = null,
    ) {
    }

    /**
     * A Records page shows its search box when it lists more objects (or forms) than this; 0:
     * always.
     */
    public function searchThreshold(): int
    {
        return $this->searchThreshold ?? self::DEFAULT_SEARCH_THRESHOLD;
    }

    public function file(BrandingFile $kind): ?string
    {
        return $this->files[$kind->value] ?? null;
    }

    public function isEmpty(): bool
    {
        return null === $this->color && [] === $this->files && null === $this->note
            && null === $this->layoutWidth && null === $this->headerHeight && null === $this->searchThreshold
            && null === $this->style;
    }

    /**
     * The text written on the colour (a button, the logo's tile): white or black, whichever
     * contrasts more with it (WCAG's relative luminance).
     */
    public function textColor(): ?string
    {
        if (null === $this->color) {
            return null;
        }
        $channels = array_map(static function (string $hex): float {
            $value = hexdec($hex) / 255;

            return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($this->color, 1), 2));
        $luminance = 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];

        // Contrast with white: 1.05 / (L + .05); with black: (L + .05) / .05. Equal at L ≈ .179.
        return $luminance > 0.179 ? '#000000' : '#ffffff';
    }
}
