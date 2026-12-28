<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI\Mcp;

use App\Module\Messaging\Application\Conversations;
use App\Shared\Mcp\McpTool;
use App\Shared\Mcp\McpToolFailed;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * send_message: a message of the person's, to members or in a conversation of theirs. Who it goes to is
 * given by name: it is what the person reads before allowing it.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class SendMessageTool implements McpTool
{
    public function __construct(
        private McpMessages $messages,
        private Conversations $conversations,
    ) {
    }

    public function name(): string
    {
        return 'send_message';
    }

    public function title(): string
    {
        return 'Send a message';
    }

    public function description(): string
    {
        return 'Sends a message to other members of the workspace, in the name of the person, who can\'t be told apart from having written it: ask them before calling it, with the text and who it goes to. Give either "to" (one member: the conversation the two have; several with "group_name": a new group) or "conversation" (a group of theirs by name, or a conversation\'s id). Name members and groups as list_message_recipients does. The text is Markdown, 5000 characters at most. Gives the conversation\'s id and its page.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'to' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 300], 'minItems' => 1, 'maxItems' => Conversations::MAX_PEOPLE - 1, 'description' => 'The members, by name.'],
                'group_name' => ['type' => 'string', 'maxLength' => Conversations::MAX_NAME, 'description' => 'With "to": the name of the new group. Needed for several members.'],
                'conversation' => ['type' => 'string', 'maxLength' => Conversations::MAX_NAME, 'description' => 'A group, by name, or a conversation, by id.'],
                'text' => ['type' => 'string', 'maxLength' => Conversations::MAX_TEXT, 'description' => 'What it says, in Markdown.'],
            ],
            'required' => ['text'],
            'additionalProperties' => false,
        ];
    }

    public function readOnly(): bool
    {
        return false;
    }

    public function destructive(): bool
    {
        return false;
    }

    public function call(array $arguments): array
    {
        $this->messages->mayWrite();
        $to = \is_array($arguments['to'] ?? null) ? $arguments['to'] : null;
        $conversation = \is_string($arguments['conversation'] ?? null) ? $arguments['conversation'] : null;
        $group = \is_string($arguments['group_name'] ?? null) ? $arguments['group_name'] : null;
        $text = \is_string($arguments['text'] ?? null) ? $arguments['text'] : '';
        if ((null === $to) === (null === $conversation) || (null !== $group && null === $to)) {
            throw new McpToolFailed('Give either "to", with "group_name" for a new group, or "conversation".');
        }
        $id = $this->messages->run(function () use ($to, $conversation, $group, $text): string {
            if (null !== $to) {
                return $this->conversations->start($this->messages->memberIds($to), $group, $text);
            }

            return $this->conversations->send($this->messages->conversationId((string) $conversation), $text)->conversationId;
        });

        return ['conversation' => $id, 'url' => '/messages/'.$id];
    }
}
