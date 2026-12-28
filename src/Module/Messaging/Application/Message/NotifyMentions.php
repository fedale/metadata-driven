<?php

declare(strict_types=1);

namespace App\Module\Messaging\Application\Message;

/**
 * As soon as a message is sent: the members it mentions are told (UnreadNotice). Its ids only, as
 * NotifyUnread.
 */
final readonly class NotifyMentions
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
