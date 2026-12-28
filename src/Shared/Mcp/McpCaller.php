<?php

declare(strict_types=1);

namespace App\Shared\Mcp;

/**
 * Who the MCP tools act for, and what they may do for them: a caller of the MCP server (an API
 * key, a personal token, an application a member allowed), or the member the in-application
 * assistant works with (docs/assistant.md). Their permissions still decide the rest.
 */
final readonly class McpCaller
{
    /**
     * @param bool        $writes         whether they may write at all: false for a token of the read scope
     * @param bool        $changesModel   whether they may change the model at all (ApiCaller::changesModel())
     * @param string      $owner          whose drafts are theirs: a member's identifier, or "key:<id>"
     * @param bool        $assistant      the in-application assistant, for the signed-in member
     * @param string|null $ref            the key's, token's or application's id; for the assistant, the conversation's
     * @param string|null $label          the key's, token's or application's name; for the assistant, its own
     * @param bool        $readsMessages  whether they may read the person's messages (ApiCaller::readsMessages()): never the
     *                                    assistant, whose model would be sent what the others wrote
     * @param bool        $writesMessages whether they may write messages as the person
     */
    public function __construct(
        public bool $writes,
        public bool $changesModel,
        public string $owner,
        public bool $assistant,
        public ?string $ref,
        public ?string $label,
        public bool $readsMessages = false,
        public bool $writesMessages = false,
    ) {
    }
}
