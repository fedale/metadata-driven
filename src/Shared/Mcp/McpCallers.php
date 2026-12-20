<?php

declare(strict_types=1);

namespace App\Shared\Mcp;

/**
 * The caller the MCP tools act for, from the request: its bearer on /mcp, or the signed-in
 * member while the in-application assistant runs the tools for them.
 */
interface McpCallers
{
    /**
     * Null when the tools act for no one: no bearer of the API, and no assistant running.
     */
    public function current(): ?McpCaller;

    /**
     * Runs $run with the tools acting for the signed-in member, through the in-application
     * assistant: a member may write and change the model as far as their permissions go. The
     * history names the assistant by $label (the model answering) and $conversation.
     *
     * @template T
     *
     * @param callable(): T $run
     *
     * @return T
     */
    public function asAssistant(string $conversation, string $label, callable $run): mixed;
}
