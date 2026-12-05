<?php

declare(strict_types=1);

namespace App\Shared\Api;

/**
 * Who an /api/ request is, when it is an API key's or a personal token's (docs/api.md): the user
 * the security token carries. What the modules writing for it need of it (the history names the
 * key or the token), without knowing the Api module.
 */
interface ApiCaller
{
    /** The key's id. */
    public function apiKeyId(): string;

    /** The key's name, as its maker gave it. */
    public function apiKeyName(): string;

    /** A personal token, acting as its member (whose email is the user's identifier). */
    public function personal(): bool;

    /** Whether it may write at all: false for a personal token of the read scope. */
    public function writes(): bool;
}
