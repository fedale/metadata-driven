<?php

declare(strict_types=1);

namespace App\Module\Assistant\Domain;

/**
 * A conversation in the list of a member's: no messages.
 */
final readonly class ConversationSummary
{
    public function __construct(
        public string $id,
        public string $title,
        public \DateTimeImmutable $updatedAt,
    ) {
    }
}
