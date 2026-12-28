<?php

declare(strict_types=1);

namespace App\Module\Messaging\Domain\Model;

/**
 * A line of the list of conversations.
 */
final readonly class ConversationSummary
{
    /**
     * @param list<Person> $people its participants, who reads the list included
     */
    public function __construct(
        public Conversation $conversation,
        public ?ChatMessage $lastMessage,
        public array $people,
    ) {
    }
}
