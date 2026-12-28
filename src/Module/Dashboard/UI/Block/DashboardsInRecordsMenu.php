<?php

declare(strict_types=1);

namespace App\Module\Dashboard\UI\Block;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Block\Contract\Dto\Current;
use App\Module\Block\Contract\Dto\MenuItem;
use App\Module\Block\Contract\Dto\PageContext;
use App\Module\Block\Contract\Icon;
use App\Module\Block\Contract\MenuExtensionInterface;
use App\Module\Dashboard\Application\Dashboards;
use App\Module\Dashboard\Application\PersonalDashboards;
use App\Module\Dashboard\Application\SharedDashboards;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The dashboards, last in the menu of the Records pages, for whoever sees one or may make one: how
 * many there are, the workspace's, one's own, then those shared with one; on the page of one of them,
 * every one under it.
 */
final readonly class DashboardsInRecordsMenu implements MenuExtensionInterface
{
    public function __construct(
        private Dashboards $dashboards,
        private PersonalDashboards $personal,
        private SharedDashboards $shared,
        private AccessCheckerInterface $access,
        private TranslatorInterface $translator,
    ) {
    }

    public function extends(): string
    {
        return 'records';
    }

    public function items(PageContext $page): array
    {
        // By name, or by id for a member's own.
        $dashboards = [...$this->dashboards->visible(), ...$this->personal->all(), ...$this->shared->all()];
        if ([] === $dashboards && !$this->access->canAdminister() && !$this->access->holds(Permissions::PERSONAL_DASHBOARDS)) {
            return [];
        }

        $siblings = [];
        $shown = $page->isUnder('dashboard_') ? $page->parameters['name'] ?? $page->parameters['id'] ?? null : null;
        if (null !== $shown) {
            foreach ($dashboards as $name => $dashboard) {
                $siblings[] = new MenuItem($dashboard->label, 'dashboard_show', ['name' => $name], current: Current::when(false, $name === $shown));
            }
        }

        return [new MenuItem(
            $this->translator->trans('dashboard.title'),
            'dashboard_index',
            icon: Icon::DASHBOARDS,
            count: \count($dashboards),
            current: Current::when($page->isUnder('dashboard_'), $page->is('dashboard_index')),
            children: $siblings,
        )];
    }
}
