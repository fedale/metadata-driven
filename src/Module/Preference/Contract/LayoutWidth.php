<?php

declare(strict_types=1);

namespace App\Module\Preference\Contract;

/**
 * How wide a workspace's pages grow at most (docs/settings.md, "Layout"): the value of the
 * --md-layout-max-width token. Standard is the application's own.
 */
enum LayoutWidth: string
{
    case Narrow = 'narrow';
    case Standard = 'standard';
    case Wide = 'wide';
    case Full = 'full';

    /** The token's value. */
    public function css(): string
    {
        return match ($this) {
            self::Narrow => '64rem',
            self::Standard => '80rem',
            self::Wide => '100rem',
            self::Full => '100%',
        };
    }

    /** In pixels, for the choice's label; null: the window's width. */
    public function pixels(): ?int
    {
        return match ($this) {
            self::Narrow => 1024,
            self::Standard => 1280,
            self::Wide => 1600,
            self::Full => null,
        };
    }
}
