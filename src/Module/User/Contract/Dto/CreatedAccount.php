<?php

declare(strict_types=1);

namespace App\Module\User\Contract\Dto;

/**
 * An account just created by an admin.
 */
final readonly class CreatedAccount
{
    public function __construct(
        public string $id,
        /** The account's email, as stored. */
        public string $email,
        /**
         * Its welcome link, when no password was given: the token is here only, never stored, for
         * the email and the page that shows it once.
         */
        public ?PasswordReset $welcomeLink = null,
    ) {
    }
}
