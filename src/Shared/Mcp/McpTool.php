<?php

declare(strict_types=1);

namespace App\Shared\Mcp;

/**
 * A tool of the workspace's MCP server (docs/mcp.md): what an assistant may call. It runs as
 * the caller of /mcp (a key's role, a token's or an application's member), with their rights,
 * as the REST API does; whatever it may not read or do, it refuses with McpToolFailed.
 *
 * Any module may offer tools: tagged #[AutoconfigureTag(McpTool::TAG)], the Api module's server
 * lists them by name.
 */
interface McpTool
{
    public const string TAG = 'app.mcp_tool';

    /** 1 to 128 characters among A-Z a-z 0-9 _ - ., unique. */
    public function name(): string;

    /** For a person: "Search records". */
    public function title(): string;

    /** For the assistant: what it does, when to call it, what it gives back. */
    public function description(): string;

    /**
     * Its arguments, a JSON Schema of an object (McpArguments checks the keywords it uses:
     * type, properties, required, additionalProperties, enum, minimum, maximum, maxLength,
     * items, minItems, maxItems).
     *
     * @return array<string, mixed>
     */
    public function inputSchema(): array;

    /** It reads only: no change anywhere. */
    public function readOnly(): bool;

    /** It may delete or overwrite (meaningful when it doesn't only read). */
    public function destructive(): bool;

    /**
     * @param array<string, mixed> $arguments as checked against inputSchema()
     *
     * @return array<string, mixed>|list<mixed> its result, as JSON
     *
     * @throws McpToolFailed what the assistant should be told, and may correct
     */
    public function call(array $arguments): array;
}
