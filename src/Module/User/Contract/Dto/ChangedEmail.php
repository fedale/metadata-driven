<?php

declare(strict_types=1);

namespace App\Module\User\Contract\Dto;

/**
 * An account's email just changed: what the notice to the old address needs.
 */
final readonly class ChangedEmail
{
    public function __construct(
        /** The address before: where the notice goes. */
        public string $email,
        public string $newEmail,
        /** The language chosen in the account's profile; null: none chosen. */
        public ?string $locale,
    ) {
    }
}
