<?php

declare(strict_types=1);

namespace App\Module\Api\Domain;

/**
 * A workspace's API key (docs/api.md): a name, the role it acts as, who made it and when, when it
 * expires, when and from where it was last used, when it was revoked. Its secret is never kept,
 * only its hash (ApiKeyStorage).
 *
 * A personal token (phase 4 of docs/internal/rest-api-plan.md) is one too: it has an owner, the
 * member it acts as, and a scope, and no role.
 */
final readonly class ApiKey
{
    /** A workspace key's token starts so: md_<prefix>_<secret>. */
    public const string KEY_MARK = 'md';

    /** A personal token's: mdp_<prefix>_<secret>. */
    public const string PERSONAL_MARK = 'mdp';

    public function __construct(
        public string $id,
        public string $name,
        /** The role a workspace key acts as; null for a personal token. */
        public ?string $role,
        /** The public part of its token, md_<prefix>_<secret>: what finds the key, shown in lists. */
        public string $prefix,
        /** Whoever made it on the admin page, by email; null: made on the command line. */
        public ?string $createdBy,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $expiresAt = null,
        public ?\DateTimeImmutable $lastUsedAt = null,
        public ?string $lastUsedIp = null,
        public ?\DateTimeImmutable $revokedAt = null,
        /** The member a personal token acts as, by email; null for a workspace key. */
        public ?string $owner = null,
        public ApiKeyScope $scope = ApiKeyScope::Write,
        /** Whether a personal token opens its member's messages too, within its scope. */
        public bool $messages = false,
    ) {
    }

    public function isPersonal(): bool
    {
        return null !== $this->owner;
    }

    /**
     * Its token's start, as a list shows it: md_<prefix>_… (mdp_ for a personal token).
     */
    public function shownToken(): string
    {
        return \sprintf('%s_%s_…', $this->isPersonal() ? self::PERSONAL_MARK : self::KEY_MARK, $this->prefix);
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
