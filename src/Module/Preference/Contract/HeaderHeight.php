<?php

declare(strict_types=1);

namespace App\Module\Preference\Contract;

/**
 * How tall a workspace's header is at least (docs/settings.md, "Layout"): the value of the
 * --md-header-height token. Standard is the application's own.
 */
enum HeaderHeight: string
{
    case Compact = 'compact';
    case Standard = 'standard';
    case Tall = 'tall';

    /** The token's value. */
    public function css(): string
    {
        return match ($this) {
            self::Compact => '3.5rem',
            self::Standard => '4rem',
            self::Tall => '5rem',
        };
    }

    /** In pixels, for the choice's label. */
    public function pixels(): int
    {
        return match ($this) {
            self::Compact => 56,
            self::Standard => 64,
            self::Tall => 80,
        };
    }
}
