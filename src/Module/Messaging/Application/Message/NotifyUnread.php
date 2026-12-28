<?php

declare(strict_types=1);

namespace App\Module\Messaging\Application\Message;

/**
 * Some minutes after a message (UnreadNotice): who has not read it is told. Its ids only, never its
 * text: the queue is no place for it.
 */
final readonly class NotifyUnread
{
    public function __construct(
        public string $workspaceId,
        public string $conversationId,
        public string $messageId,
        /** The language of who wrote, for whoever chose none. */
        public string $locale,
    ) {
    }
}
