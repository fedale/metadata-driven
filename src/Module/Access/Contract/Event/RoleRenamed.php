<?php

declare(strict_types=1);

namespace App\Module\Access\Contract\Event;

/**
 * A role of the workspace renamed, inside the transaction that renames it: whatever names it
 * elsewhere follows.
 */
final readonly class RoleRenamed
{
    public function __construct(
        public string $role,
        public string $newName,
    ) {
    }
}
