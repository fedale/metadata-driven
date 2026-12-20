<?php

declare(strict_types=1);

namespace App\Module\Api\Domain\OAuth;

/**
 * An application a member may allow to act for them (OAuth 2): its client_id, its name, where
 * the authorization server may send a member back, and whether it holds a secret.
 */
final readonly class OAuthClient
{
    /**
     * @param list<string> $redirectUris
     */
    public function __construct(
        public string $id,
        public string $clientId,
        public string $name,
        public OAuthClientKind $kind,
        public array $redirectUris,
        public bool $confidential,
        public ?string $createdBy,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $metadataFetchedAt = null,
        public ?\DateTimeImmutable $lastUsedAt = null,
        public ?\DateTimeImmutable $revokedAt = null,
    ) {
    }

    public function isRevoked(): bool
    {
        return null !== $this->revokedAt;
    }

    /** The host its members are sent back to, shown on the consent page. */
    public function redirectHost(): string
    {
        $hosts = array_values(array_unique(array_filter(array_map(static fn (string $uri): ?string => parse_url($uri, \PHP_URL_HOST) ?: null, $this->redirectUris))));

        return implode(', ', $hosts);
    }
}
