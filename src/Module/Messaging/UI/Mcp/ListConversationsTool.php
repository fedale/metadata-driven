<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI\Mcp;

use App\Module\Messaging\Application\Conversations;
use App\Module\Messaging\Domain\Model\ChatMessage;
use App\Module\Messaging\Domain\Model\ConversationSummary;
use App\Module\Messaging\UI\Api\MessageJson;
use App\Shared\Mcp\McpTool;
use App\Shared\Mcp\NotForAssistant;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * list_conversations: the person's, as the REST API lists them.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class ListConversationsTool implements NotForAssistant
{
    public function __construct(
        private McpMessages $messages,
        private Conversations $conversations,
        private MessageJson $json,
    ) {
    }

    public function name(): string
    {
        return 'list_conversations';
    }

    public function title(): string
    {
        return 'List conversations';
    }

    public function description(): string
    {
        return 'The person\'s conversations with other members, the latest first: each with its id, title, participants, how many of its messages are unread, and its last message. Read one with read_conversation. Marks nothing read.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['unread' => ['type' => 'boolean', 'description' => 'Only those with unread messages.']],
            'additionalProperties' => false,
        ];
    }

    public function readOnly(): bool
    {
        return true;
    }

    public function destructive(): bool
    {
        return false;
    }

    public function call(array $arguments): array
    {
        $this->messages->mayRead();
        $summaries = $this->conversations->all();
        if (true === ($arguments['unread'] ?? null)) {
            $summaries = array_values(array_filter($summaries, static fn (ConversationSummary $summary): bool => $summary->conversation->unread() > 0));
        }
        $last = array_column($this->json->messages(array_values(array_filter(array_map(static fn (ConversationSummary $summary): ?ChatMessage => $summary->lastMessage, $summaries)))), null, 'conversation');

        return [
            'conversations' => array_map(fn (ConversationSummary $summary): array => $this->json->conversation($summary->conversation, $summary->people) + ['lastMessage' => $last[$summary->conversation->id] ?? null], $summaries),
            'unread' => $this->conversations->unreadCount(),
        ];
    }
}
