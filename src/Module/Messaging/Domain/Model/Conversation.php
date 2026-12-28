<?php

declare(strict_types=1);

namespace App\Module\Messaging\Domain\Model;

/**
 * A conversation as one of its participants has it: what is theirs is how far they read.
 */
final readonly class Conversation
{
    public function __construct(
        public string $id,
        public ConversationKind $kind,
        /** A group's; a direct conversation is named after the other member. */
        public ?string $name,
        /** The position of its last message: they are counted from 1, a deleted one keeping its place. */
        public int $lastPosition,
        /** Raised by every change of its messages (sent, edited, deleted, reacted to). */
        public int $revision,
        public \DateTimeImmutable $lastMessageAt,
        public int $lastReadPosition,
    ) {
    }

    public function isGroup(): bool
    {
        return ConversationKind::Group === $this->kind;
    }

    public function unread(): int
    {
        return max(0, $this->lastPosition - $this->lastReadPosition);
    }
}
