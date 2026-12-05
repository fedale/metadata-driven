<?php

declare(strict_types=1);

namespace App\Module\Api\Domain;

/**
 * A workspace's API key (docs/api.md): a name, the role it acts as, who made it and when, when it
 * expires, when and from where it was last used, when it was revoked. Its secret is never kept,
 * only its hash (ApiKeyStorage).
 */
final readonly class ApiKey
{
    public function __construct(
        public string $id,
        public string $name,
        public string $role,
        /** The public part of its token, md_<prefix>_<secret>: what finds the key, shown in lists. */
        public string $prefix,
        /** Whoever made it on the admin page, by email; null: made on the command line. */
        public ?string $createdBy,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $expiresAt = null,
        public ?\DateTimeImmutable $lastUsedAt = null,
        public ?string $lastUsedIp = null,
        public ?\DateTimeImmutable $revokedAt = null,
    ) {
    }

    public function isRevoked(): bool
    {
        return null !== $this->revokedAt;
    }

    public function isExpired(\DateTimeImmutable $now): bool
    {
        return null !== $this->expiresAt && $this->expiresAt <= $now;
    }

    public function status(\DateTimeImmutable $now): ApiKeyStatus
    {
        return match (true) {
            $this->isRevoked() => ApiKeyStatus::Revoked,
            $this->isExpired($now) => ApiKeyStatus::Expired,
            default => ApiKeyStatus::Active,
        };
    }
}
