<?php

declare(strict_types=1);

namespace App\Shared\Mcp;

/**
 * A prompt of the MCP server (docs/mcp.md): a conversation's start a person picks in their
 * assistant, with its arguments filled in. Implementers are tagged
 * #[AutoconfigureTag(McpPrompt::TAG)].
 */
interface McpPrompt
{
    public const string TAG = 'app.mcp_prompt';

    public function name(): string;

    public function title(): string;

    public function description(): string;

    /**
     * @return list<array{name: string, description: string, required: bool}>
     */
    public function arguments(): array;

    /**
     * The messages, the arguments filled in (every one a string, the required ones given).
     *
     * @param array<string, string> $arguments
     *
     * @return list<array{role: 'user'|'assistant', text: string}>
     */
    public function messages(array $arguments): array;
}
