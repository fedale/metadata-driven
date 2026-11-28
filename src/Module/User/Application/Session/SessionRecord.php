<?php

declare(strict_types=1);

namespace App\Module\User\Application\Session;

/**
 * One session of an account in the registry (SessionRegistry): a browser signed in to a workspace,
 * or to the system console.
 */
final readonly class SessionRecord
{
    public function __construct(
        /** 128 random bits, hex; the session's token carries it (SecurityUser::getSessionId()). */
        public string $id,
        public string $userId,
        /** Null: the system console. */
        public ?string $workspaceId,
        public \DateTimeImmutable $createdAt,
        /** Its last request, written once a minute at most. */
        public \DateTimeImmutable $lastSeenAt,
        /** Until when it may still be in use: its PHP session's, or its "keep me signed in" cookie's. */
        public \DateTimeImmutable $activeUntil,
        public ?\DateTimeImmutable $revokedAt = null,
        /** The series of its "keep me signed in" token (core.rememberme_token), if it has one. */
        public ?string $rememberMeSeries = null,
        /** Truncated (SessionPolicy::truncateIp()). */
        public ?string $ip = null,
        public ?string $userAgent = null,
    ) {
    }

    public function isRevoked(): bool
    {
        return null !== $this->revokedAt;
    }

    /**
     * Whether it may still be in use at $now: not revoked, not past its lifetime.
     */
    public function isActiveAt(\DateTimeImmutable $now): bool
    {
        return !$this->isRevoked() && $this->activeUntil > $now;
    }
}
