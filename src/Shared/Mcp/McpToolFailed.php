<?php

declare(strict_types=1);

namespace App\Shared\Mcp;

/**
 * A tool's call that could not be done: an object or a record unknown or not readable, an
 * argument refused. Its message goes back to the assistant as the tool's result (isError), for
 * it to correct its call or tell the person: safe to show, and in English.
 */
final class McpToolFailed extends \RuntimeException
{
}
