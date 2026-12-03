<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Workspace\Domain;

enum DomainState: string
{
    /** Set, its TXT record never found yet: it doesn't answer. */
    case Pending = 'pending';
    /** Its record found at the last check: it answers. */
    case Verified = 'verified';
    /** Its record missing since a check, within the grace period: it still answers. */
    case Failing = 'failing';
    /** Its record missing for longer than the grace period: it no longer answers. */
    case Lapsed = 'lapsed';
}
