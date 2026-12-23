<?php

declare(strict_types=1);

namespace App\Module\Access\Contract\Event;

/**
 * A role of the workspace deleted, inside the transaction that deletes it: whatever names it
 * elsewhere lets it go.
 */
final readonly class RoleDeleted
{
    public function __construct(public string $role)
    {
    }
}
