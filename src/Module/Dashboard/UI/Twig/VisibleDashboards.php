<?php

declare(strict_types=1);

namespace App\Module\Dashboard\UI\Twig;

use App\Module\Dashboard\Application\Dashboards;
use App\Module\Dashboard\Domain\Model\DashboardDefinition;
use Twig\Attribute\AsTwigFunction;

/**
 * The dashboards one may see, for the sidebar of the Records pages.
 */
final readonly class VisibleDashboards
{
    public function __construct(
        private Dashboards $dashboards,
    ) {
    }

    /**
     * @return array<string, DashboardDefinition> by name
     */
    #[AsTwigFunction('visible_dashboards')]
    public function visible(): array
    {
        return $this->dashboards->visible();
    }
}
