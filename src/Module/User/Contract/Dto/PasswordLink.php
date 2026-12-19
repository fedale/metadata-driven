<?php

declare(strict_types=1);

namespace App\Module\User\Contract\Dto;

/**
 * An open link to choose a password: pending, not expired, its account active.
 */
final readonly class PasswordLink
{
    public function __construct(
        /** The account's email, as stored. */
        public string $email,
        /** The welcome link of an account an admin created, not a reset asked for. */
        public bool $welcome,
    ) {
    }
}
