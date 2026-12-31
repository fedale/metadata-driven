<?php

declare(strict_types=1);

namespace App\Module\User\Contract\Event;

/**
 * An account's password changed: by the person after their current one, or reset through a link
 * or on the command line.
 * Its sessions end (UserManager); each module ends what was allowed with the old one: a new
 * password is how an account is taken back from whoever held it.
 */
final readonly class AccountPasswordChanged
{
    public function __construct(
        public string $email,
        public string $userId,
        /** Reset through a link mailed to the address or by user:password, not changed after the current password. */
        public bool $reset = false,
    ) {
    }
}
