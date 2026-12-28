<?php

declare(strict_types=1);

namespace App\Module\Messaging\Domain\Model;

final readonly class ChatMessage
{
    public function __construct(
        public string $id,
        public string $conversationId,
        /** The id of the author's account; null: deleted since. */
        public ?string $authorId,
        public int $position,
        /** The conversation's revision of its last change. */
        public int $revision,
        /** The message it answers, of the same conversation. */
        public ?string $replyToId,
        /** Markdown, as written; empty once deleted. */
        public string $body,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $editedAt = null,
        public ?\DateTimeImmutable $deletedAt = null,
        /** The name of the workflow that sent it in its author's name; null: they wrote it. */
        public ?string $workflow = null,
    ) {
    }

    public function isDeleted(): bool
    {
        return null !== $this->deletedAt;
    }
}
