<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Dashboard\Domain\Model\DashboardDefinition;

/**
 * The dashboards a section of the navigation lists, or those in none (label null).
 */
final readonly class DashboardSection
{
    /**
     * @param array<string, DashboardDefinition> $dashboards by name
     */
    public function __construct(
        public ?string $label,
        public array $dashboards,
    ) {
    }
}
