<?php

declare(strict_types=1);

namespace App\Module\Dashboard\UI\Twig;

use App\Module\Dashboard\Application\Dashboards;
use App\Module\Dashboard\Application\PersonalDashboards;
use App\Module\Dashboard\Application\SharedDashboards;
use App\Module\Dashboard\Domain\Model\DashboardDefinition;
use Twig\Attribute\AsTwigFunction;

/**
 * The dashboards one may see, the workspace's, one's own, then those shared with one, for the sidebar
 * every page of the workspace has (templates/_sidebar.html.twig).
 */
final readonly class VisibleDashboards
{
    public function __construct(
        private Dashboards $dashboards,
        private PersonalDashboards $personal,
        private SharedDashboards $shared,
    ) {
    }

    /**
     * @return array<string, DashboardDefinition> by name, or id for a member's own
     */
    #[AsTwigFunction('visible_dashboards')]
    public function visible(): array
    {
        return [...$this->dashboards->visible(), ...$this->personal->all(), ...$this->shared->all()];
    }
}
