<?php

declare(strict_types=1);

namespace App\Module\User\Contract\Event;

/**
 * An account is being deleted, nobody refused: each module deletes what it keeps of it by its email
 * (the RBAC assignments of every workspace, the notifications). The account itself goes right
 * after, so that an address signing up again finds nothing left of the one before.
 */
final readonly class AccountDeleting
{
    public function __construct(
        public string $email,
        public string $userId,
    ) {
    }
}
