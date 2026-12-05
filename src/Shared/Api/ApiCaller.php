<?php

declare(strict_types=1);

namespace App\Shared\Api;

/**
 * Who an /api/ request is, when it is an API key's (docs/api.md): the user the security token
 * carries. What the modules writing for it need of it (the history names the key), without
 * knowing the Api module.
 */
interface ApiCaller
{
    /** The key's id. */
    public function apiKeyId(): string;

    /** The key's name, as its maker gave it. */
    public function apiKeyName(): string;
}
