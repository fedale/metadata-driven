<?php

declare(strict_types=1);

namespace App\Module\Messaging\Domain\Model;

/**
 * A participant or an author, as the conversations show them: one who left the workspace too.
 */
final readonly class Person
{
    public function __construct(
        public string $userId,
        public string $email,
        /** The full name, or the email. */
        public string $name,
        /** The version of the photo, which its URL names; null: none. */
        public ?string $photo,
        /** Whether they may sign in to the workspace: a member, their account active. */
        public bool $active,
    ) {
    }
}
