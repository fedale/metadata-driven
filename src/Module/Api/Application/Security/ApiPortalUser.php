<?php

declare(strict_types=1);

namespace App\Module\Api\Application\Security;

use App\Module\Api\Domain\OAuth\OAuthAccess;
use App\Module\Api\Domain\OAuth\OAuthScope;
use App\Module\Portal\Contract\Dto\PortalIdentityView;
use App\Module\Portal\Contract\PortalPrincipalInterface;

/**
 * Who an /api/ request with a portal application's access token is (phase 2 of
 * docs/internal/portal-plan.md): the portal user who allowed it. Its identifier is "portal:<id>",
 * so the RBAC checks answer with their portal roles (records and fields only), and
 * $MY_RECORD.<object> is their record; the history names the application, and the user by their
 * record. Its scopes narrow it as an application's do.
 */
final readonly class ApiPortalUser implements ApiUser, PortalPrincipalInterface
{
    /**
     * @param list<string> $roles the identity's portal roles
     */
    public function __construct(
        public OAuthAccess $access,
        public PortalIdentityView $identity,
        private array $roles,
    ) {
        if ($access->member !== $identity->identifier) {
            throw new \InvalidArgumentException('A portal application acts for the identity that allowed it.');
        }
    }

    public function getRoles(): array
    {
        return array_values(array_unique([self::ROLE, ...$this->roles]));
    }

    /**
     * @return non-empty-string
     */
    public function getUserIdentifier(): string
    {
        $identifier = $this->identity->identifier;
        \assert('' !== $identifier);

        return $identifier;
    }

    public function portalObject(): string
    {
        return $this->identity->object;
    }

    public function portalRecordId(): string
    {
        return $this->identity->recordId;
    }

    public function apiKeyId(): string
    {
        return $this->access->client->id;
    }

    public function apiKeyName(): string
    {
        return $this->access->client->name;
    }

    /** Acting for a person, as a member's application does: the history's author is them. */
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
        return false;
    }

    public function readsMessages(): bool
    {
        return false;
    }

    public function writesMessages(): bool
    {
        return false;
    }

    public function rateLimitKey(): string
    {
        return 'app:'.$this->access->client->id.':'.$this->identity->identifier;
    }
}
