<?php

declare(strict_types=1);

namespace App\Module\Block\Contract\Dto;

/**
 * Where the page shown is, for an item of a menu.
 */
enum Current
{
    case No;
    /** The page is one of those under the item: a record's, for the objects. */
    case Under;
    /** The page is the one the item opens. */
    case Page;

    public static function when(bool $under, bool $page): self
    {
        return $page ? self::Page : ($under ? self::Under : self::No);
    }
}
