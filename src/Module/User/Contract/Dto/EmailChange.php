<?php

declare(strict_types=1);

namespace App\Module\User\Contract\Dto;

/**
 * A change of email just asked for: what the email to the new address needs. The token is in the
 * link only, never stored.
 */
final readonly class EmailChange
{
    public function __construct(
        /** The account's email now, as stored. */
        public string $email,
        /** The address asked for, normalized: where the link goes. */
        public string $newEmail,
        public string $token,
        public \DateTimeImmutable $expiresAt,
        /** The language chosen in the account's profile; null: none chosen. */
        public ?string $locale,
        /**
         * The formats chosen in the profile, for the expiry the email writes.
         *
         * @var array<string, string|null>
         */
        public array $formats = [],
    ) {
    }
}
