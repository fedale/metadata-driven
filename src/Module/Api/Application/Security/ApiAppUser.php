<?php

declare(strict_types=1);

namespace App\Module\Api\Application\Security;

use App\Module\Api\Domain\OAuth\OAuthAccess;
use App\Module\Api\Domain\OAuth\OAuthScope;

/**
 * Who an /api/ request with an application's access token is (OAuth 2, phase 0 of
 * docs/internal/mcp-plan.md): the member who allowed it, as a personal token is. Its identifier
 * is the member's email, so the RBAC checks answer for the member; the history names the
 * application. Its scopes narrow it (ApiTokenScope refuses the writes of one without
 * records:write).
 */
final readonly class ApiAppUser implements ApiUser
{
    /** @var non-empty-string the member's email */
    private string $member;

    /**
     * @param list<string> $roles the member's roles in the workspace
     */
    public function __construct(
        public OAuthAccess $access,
        private array $roles,
    ) {
        if ('' === $access->member) {
            throw new \InvalidArgumentException('An application acts for a member.');
        }
        $this->member = $access->member;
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
        return $this->access->client->id;
    }

    public function apiKeyName(): string
    {
        return $this->access->client->name;
    }

    public function personal(): bool
    {
        return true;
    }

    public function app(): bool
    {
        return true;
    }

    public function reads(): bool
    {
        return OAuthScope::reads($this->access->scopes);
    }

    public function writes(): bool
    {
        return OAuthScope::writes($this->access->scopes);
    }

    public function changesModel(): bool
    {
        return OAuthScope::changesModel($this->access->scopes);
    }

    public function readsMessages(): bool
    {
        return OAuthScope::readsMessages($this->access->scopes);
    }

    public function writesMessages(): bool
    {
        return OAuthScope::writesMessages($this->access->scopes);
    }

    /** An application's member: one claude.ai's requests are not another member's. */
    public function rateLimitKey(): string
    {
        return 'app:'.$this->access->client->id.':'.$this->access->member;
    }
}
