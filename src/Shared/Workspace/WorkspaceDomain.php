<?php

declare(strict_types=1);

namespace App\Shared\Workspace;

/**
 * A workspace's own domain, as core.workspace_domain keeps it, with what its admin needs to prove
 * it: the TXT record to publish.
 */
final readonly class WorkspaceDomain
{
    public function __construct(
        public string $workspaceId,
        public string $domain,
        public string $token,
        public ?\DateTimeImmutable $verifiedAt,
        public ?\DateTimeImmutable $lastCheckedAt,
        public ?\DateTimeImmutable $failingSince,
    ) {
    }

    /** The TXT record's name: _md-verify.<domain>. */
    public function recordName(): string
    {
        return WorkspaceDomains::RECORD_PREFIX.$this->domain;
    }

    public function state(\DateTimeImmutable $now): WorkspaceDomainState
    {
        return match (true) {
            null === $this->verifiedAt => WorkspaceDomainState::Pending,
            null === $this->failingSince => WorkspaceDomainState::Verified,
            $this->failingSince > $now->modify(\sprintf('-%d days', WorkspaceDomains::GRACE_DAYS)) => WorkspaceDomainState::Failing,
            default => WorkspaceDomainState::Lapsed,
        };
    }
}
