<?php

declare(strict_types=1);

namespace App\Module\Api\Application\Security;

use App\Module\Api\Domain\ApiKey;
use App\Module\Api\Domain\ApiKeyScope;

/**
 * Who an /api/ request with a personal token is: its member (phase 4 of
 * docs/internal/rest-api-plan.md). Its identifier is the member's email, so the RBAC checks
 * (fedale/rbac-bundle's AccessManager reads the assignments of the token's user) answer for the
 * member, their restricted fields included; the history names them, and a workflow its write
 * triggers runs for them. Its scope narrows it (ApiTokenScope refuses a read token's writes).
 */
final readonly class ApiTokenUser implements ApiUser
{
    /** @var non-empty-string the member's email */
    private string $member;

    /**
     * @param list<string> $roles the member's roles in the workspace
     *
     * @throws \InvalidArgumentException a workspace key, no member's token
     */
    public function __construct(
        public ApiKey $key,
        private array $roles,
    ) {
        $owner = $key->owner;
        if (null === $owner || '' === $owner) {
            throw new \InvalidArgumentException('A workspace key is no personal token.');
        }
        $this->member = $owner;
    }

    public function getRoles(): array
    {
        return array_values(array_unique([self::ROLE, ...$this->roles]));
    }

    public function getUserIdentifier(): string
    {
        return $this->member;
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
        return true;
    }

    public function app(): bool
    {
        return false;
    }

    public function reads(): bool
    {
        return true;
    }

    public function writes(): bool
    {
        return ApiKeyScope::Write === $this->key->scope;
    }

    public function changesModel(): bool
    {
        return $this->writes();
    }

    public function readsMessages(): bool
    {
        return $this->key->messages;
    }

    public function writesMessages(): bool
    {
        return $this->key->messages && $this->writes();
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
