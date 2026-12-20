<?php

declare(strict_types=1);

namespace App\Module\Api\Application\Mcp;

/**
 * A JSON-RPC error of the MCP server: its code, its message, its data, and the HTTP status the
 * transport answers it with.
 */
final class McpError extends \RuntimeException
{
    public const int PARSE_ERROR = -32700;
    public const int INVALID_REQUEST = -32600;
    public const int METHOD_NOT_FOUND = -32601;
    public const int INVALID_PARAMS = -32602;
    public const int INTERNAL_ERROR = -32603;
    /** 2026-07-28: a header that doesn't say what the body says, or none. */
    public const int HEADER_MISMATCH = -32020;
    /** 2026-07-28: a protocol revision the server doesn't speak. */
    public const int UNSUPPORTED_PROTOCOL_VERSION = -32022;

    /**
     * @param array<string, mixed>|null $data
     */
    public function __construct(
        public readonly int $rpcCode,
        string $message,
        public readonly int $status = 200,
        public readonly ?array $data = null,
    ) {
        parent::__construct($message);
    }
}
