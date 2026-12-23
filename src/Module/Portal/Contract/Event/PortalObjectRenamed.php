<?php

declare(strict_types=1);

namespace App\Module\Portal\Contract\Event;

/**
 * A portal object renamed with its object: whatever names it outside the workspace's data schema
 * follows (an application registered for its portal). Dispatched inside the rename's transaction.
 */
final readonly class PortalObjectRenamed
{
    public function __construct(
        public string $object,
        public string $newName,
    ) {
    }
}
