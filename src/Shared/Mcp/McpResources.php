<?php

declare(strict_types=1);

namespace App\Shared\Mcp;

/**
 * Resources of the workspace's MCP server (docs/mcp.md): what an assistant, or the person
 * through it, may read by address. As the caller of /mcp may read them.
 *
 * Any module may offer some: tagged #[AutoconfigureTag(McpResources::TAG)], the Api module's
 * server asks each one.
 */
interface McpResources
{
    public const string TAG = 'app.mcp_resources';

    /** The scheme of the resources' addresses: metadata-driven://... */
    public const string SCHEME = 'metadata-driven://';

    /**
     * The resources listed, as the caller may read them.
     *
     * @return list<array{uri: string, name: string, title?: string, description?: string, mimeType?: string}>
     */
    public function list(): array;

    /**
     * Templates of addresses (RFC 6570) of resources too many to list.
     *
     * @return list<array{uriTemplate: string, name: string, title?: string, description?: string, mimeType?: string}>
     */
    public function templates(): array;

    /**
     * A resource's content, null for an address that isn't one of these resources (another
     * provider's, or none).
     *
     * @return array{mimeType: string, text: string}|null
     *
     * @throws McpToolFailed one of these addresses, but nothing the caller may read there
     */
    public function read(string $uri): ?array;
}
