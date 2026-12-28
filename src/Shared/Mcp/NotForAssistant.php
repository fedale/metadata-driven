<?php

declare(strict_types=1);

namespace App\Shared\Mcp;

/**
 * A tool of the MCP server that the in-application assistant is not given: what it reads would go to
 * the installation's model without the person having connected it themselves (docs/assistant.md).
 */
interface NotForAssistant extends McpTool
{
}
