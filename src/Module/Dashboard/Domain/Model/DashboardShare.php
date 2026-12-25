<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Domain\Model;

/**
 * Whom a member's own dashboard is shared with: another member, by email, or whoever holds a role.
 */
final readonly class DashboardShare
{
    public function __construct(
        public string $id,
        public ?string $email,
        public ?string $role,
    ) {
    }
}
