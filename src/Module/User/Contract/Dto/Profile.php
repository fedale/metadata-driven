<?php

declare(strict_types=1);

namespace App\Module\User\Contract\Dto;

/**
 * The signed-in user's own account, as the account page shows it.
 */
final readonly class Profile
{
    /**
     * The colour themes a user may choose: light, dark, or auto (the device's, whatever the
     * workspace's or the system's); none chosen: the workspace's, else the system's
     * (docs/settings.md).
     */
    public const array THEMES = ['light', 'dark', 'auto'];

    /** The language of an account that wants the browser's, whatever the workspace's or the system's. */
    public const string AUTO_LOCALE = 'auto';

    public function __construct(
        public string $email,
        public ?string $firstName,
        public ?string $lastName,
        /** Whether the notifications come by email too. */
        public bool $notifyByEmail = false,
        /** The colour theme, one of THEMES; null: inherited from the workspace or the system. */
        public ?string $theme = null,
        public ?string $userId = null,
        /** The version of the photo, which its URL names; null: none. */
        public ?string $photo = null,
        /** The language, an enabled locale or AUTO_LOCALE; null: inherited from the workspace or the system. */
        public ?string $locale = null,
    ) {
    }
}
