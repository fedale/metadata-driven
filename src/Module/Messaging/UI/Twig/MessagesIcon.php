<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI\Twig;

use App\Module\Messaging\Application\Conversations;
use App\Module\Messaging\Application\MessagingAccess;
use Twig\Attribute\AsTwigFunction;

/**
 * The icon of the messages in the top bar. Read per call, never kept: the service lives across
 * requests in a worker.
 */
final readonly class MessagesIcon
{
    public function __construct(
        private MessagingAccess $access,
        private Conversations $conversations,
    ) {
    }

    #[AsTwigFunction('messages_available')]
    public function available(): bool
    {
        return $this->access->available();
    }

    #[AsTwigFunction('unread_messages')]
    public function unread(): int
    {
        return $this->conversations->unreadCount();
    }
}
