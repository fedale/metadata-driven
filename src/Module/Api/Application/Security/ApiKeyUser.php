<?php

declare(strict_types=1);

namespace App\Module\Api\Application\Security;

use App\Module\Api\Domain\ApiKey;

/**
 * Who an /api/ request is: its key, acting as the key's role. The role is the token's, so the
 * RBAC checks (fedale/rbac-bundle's AccessManager seeds them with the token's roles) answer for
 * it, as for a member holding only that role; ROLE_API lets it through the door
 * (security.yaml's access_control).
 *
 * Its identifier, "api-key:<id>", is no email: no member's assignments are read for it.
 */
final readonly class ApiKeyUser implements ApiUser
{
    public const string IDENTIFIER_PREFIX = 'api-key:';

    public function __construct(
        public ApiKey $key,
    ) {
    }

    public function getRoles(): array
    {
        return [self::ROLE, (string) $this->key->role];
    }

    public function getUserIdentifier(): string
    {
        return self::IDENTIFIER_PREFIX.$this->key->id;
    }

    public function apiKeyId(): string
    {
        return $this->key->id;
    }

    public function apiKeyName(): string
    {
        return $this->key->name;
    }

    public function personal(): bool
    {
        return false;
    }

    public function app(): bool
    {
        return false;
    }

    /** Its role says what it writes. */
    public function reads(): bool
    {
        return true;
    }

    public function writes(): bool
    {
        return true;
    }

    public function changesModel(): bool
    {
        return true;
    }

    public function readsMessages(): bool
    {
        return false;
    }

    public function writesMessages(): bool
    {
        return false;
    }

    public function apiKey(): ApiKey
    {
        return $this->key;
    }

    public function rateLimitKey(): string
    {
        return $this->key->id;
    }
}
