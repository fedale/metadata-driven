<?php

declare(strict_types=1);

namespace App\Module\Preference\Contract;

/**
 * A file of a workspace's branding (docs/settings.md, "Branding").
 */
enum BrandingFile: string
{
    /** Drawn white on the colour, 40×40: the top bar, the sign-in card. SVG or PNG. */
    case Logo = 'logo';

    /** The sign-in page, beside the form. JPEG, PNG or WebP, kept as WebP. */
    case Foreground = 'foreground';

    /** The sign-in page, behind everything. JPEG, PNG or WebP, kept as WebP. */
    case Background = 'background';

    /** The icon of the browser's tab, 32×32. ICO, PNG or SVG. */
    case Favicon = 'favicon';

    /** The largest file taken, in bytes. */
    public function maxBytes(): int
    {
        return match ($this) {
            self::Logo => 1024 * 1024,
            self::Favicon => 100 * 1024,
            self::Foreground, self::Background => 5 * 1024 * 1024,
        };
    }

    /**
     * The extensions a stored file of this kind has.
     *
     * @return list<string>
     */
    public function extensions(): array
    {
        return match ($this) {
            self::Logo => ['svg', 'png'],
            self::Favicon => ['ico', 'png', 'svg'],
            self::Foreground, self::Background => ['webp'],
        };
    }
}
