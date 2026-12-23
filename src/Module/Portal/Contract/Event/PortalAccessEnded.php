<?php

declare(strict_types=1);

namespace App\Module\Portal\Contract\Event;

/**
 * A portal identity may no longer act: deactivated, or removed (its access taken, its record or
 * its object deleted). Whatever acts for it stops (the applications it allowed lose their tokens).
 * Dispatched inside the change's transaction.
 */
final readonly class PortalAccessEnded
{
    public function __construct(
        /** "portal:<id>" */
        public string $identifier,
    ) {
    }
}
