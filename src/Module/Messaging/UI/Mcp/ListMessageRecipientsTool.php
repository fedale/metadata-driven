<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI\Mcp;

use App\Module\Messaging\Application\Conversations;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * list_message_recipients: whom one may write to, and one's groups. Names only: what is written
 * between them is not here, so the in-application assistant has it too.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class ListMessageRecipientsTool implements McpTool
{
    public function __construct(
        private McpMessages $messages,
        private Conversations $conversations,
    ) {
    }

    public function name(): string
    {
        return 'list_message_recipients';
    }

    public function title(): string
    {
        return 'List who can be written to';
    }

    public function description(): string
    {
        return 'The members of the workspace the person may write a message to, and the groups they are in, each with its id and its name. Call it before send_message, to name them as they are called here.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => (object) [], 'additionalProperties' => false];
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
        $this->messages->mayList();

        return ['members' => self::rows($this->messages->members()), 'groups' => self::rows($this->conversations->groups())];
    }

    /**
     * @param array<string, string> $names id => name
     *
     * @return list<array{id: string, name: string}>
     */
    private static function rows(array $names): array
    {
        return array_map(static fn (string $id, string $name): array => ['id' => $id, 'name' => $name], array_keys($names), array_values($names));
    }
}
