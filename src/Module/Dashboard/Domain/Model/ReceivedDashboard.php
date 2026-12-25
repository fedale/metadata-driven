<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Domain\Model;

/**
 * A dashboard another member shared, with the email of who made it.
 */
final readonly class ReceivedDashboard
{
    public function __construct(
        public Dashboard $dashboard,
        public string $owner,
    ) {
    }
}
