<?php

declare(strict_types=1);

namespace App\Module\Portal\Contract\Event;

/**
 * A portal identity's password set, changed or reset: whatever acts for it on the old one's
 * strength stops (the applications it allowed lose their tokens), as a password reset is how an
 * account is taken back. Dispatched once the new password is saved.
 */
final readonly class PortalPasswordChanged
{
    public function __construct(
        /** "portal:<id>" */
        public string $identifier,
    ) {
    }
}
