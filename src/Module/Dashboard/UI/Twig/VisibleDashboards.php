<?php

declare(strict_types=1);

namespace App\Module\Dashboard\UI\Twig;

use App\Module\Dashboard\Application\Dashboards;
use App\Module\Dashboard\Application\PersonalDashboards;
use App\Module\Dashboard\Domain\Model\DashboardDefinition;
use Twig\Attribute\AsTwigFunction;

/**
 * The dashboards one may see, the workspace's then one's own, for the sidebar of the Records pages.
 */
final readonly class VisibleDashboards
{
    public function __construct(
        private Dashboards $dashboards,
        private PersonalDashboards $personal,
    ) {
    }

    /**
     * @return array<string, DashboardDefinition> by name, or id for one's own
     */
    #[AsTwigFunction('visible_dashboards')]
    public function visible(): array
    {
        return [...$this->dashboards->visible(), ...$this->personal->all()];
    }
}
