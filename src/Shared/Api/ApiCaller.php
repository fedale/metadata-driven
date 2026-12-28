<?php

declare(strict_types=1);

namespace App\Shared\Api;

/**
 * Who an /api/ request is, when it is an API key's, a personal token's or an application's
 * (docs/api.md): the user the security token carries. What the modules writing for it need of it
 * (the history names the key, the token or the application), without knowing the Api module.
 */
interface ApiCaller
{
    /** The key's id. */
    public function apiKeyId(): string;

    /** The key's name, as its maker gave it. */
    public function apiKeyName(): string;

    /**
     * A personal token, or an application a member allowed (OAuth 2), acting as its member (whose
     * email is the user's identifier).
     */
    public function personal(): bool;

    /** An application a member allowed: apiKeyId() is the application's id, apiKeyName() its name. */
    public function app(): bool;

    /** Whether it may read the records and their model: false for an application given the messages only. */
    public function reads(): bool;

    /** Whether it may write the records at all: false for a personal token of the read scope. */
    public function writes(): bool;

    /**
     * Whether it may change the model at all, its permissions permitting (the MCP server's model
     * tools): a key, a personal token of the write scope, an application allowed model:write.
     */
    public function changesModel(): bool;

    /**
     * Whether it may read its member's messages (docs/messages.md): a personal token or an
     * application they said so of. Never a key, which acts as no one.
     */
    public function readsMessages(): bool;

    /** Whether it may write messages as its member. */
    public function writesMessages(): bool;
}
