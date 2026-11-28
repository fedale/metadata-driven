<?php

declare(strict_types=1);

namespace App\Module\User\Application\Photo;

/**
 * The squares a profile photo is kept in: the account page and the members' list show the large
 * one, the top bar the small one (twice its size in CSS pixels, for sharp screens).
 */
enum PhotoSize: string
{
    case Large = 'large';
    case Small = 'small';

    public function pixels(): int
    {
        return match ($this) {
            self::Large => 256,
            self::Small => 64,
        };
    }
}
