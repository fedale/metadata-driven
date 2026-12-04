<?php

declare(strict_types=1);

namespace App\Shared\Workspace;

/**
 * A verified domain's TXT record was found missing: its grace period starts
 * (WorkspaceDomains::GRACE_DAYS), past which it stops answering. Raised once, when the record goes
 * missing, not at every check that still misses it.
 */
final readonly class WorkspaceDomainFailing
{
    public function __construct(
        public Workspace $workspace,
        public WorkspaceDomain $domain,
    ) {
    }
}
