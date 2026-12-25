<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Model\DashboardDefinition;
use App\Module\Dashboard\Domain\Repository\DashboardRepository;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemKind;
use App\Module\Metadata\Contract\WorkspaceNavigationInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * The workspace's dashboards as their readers meet them: those of everyone, those of their roles,
 * and all of them for who manages the model. Seeing a dashboard gives no right on what its tiles show: each
 * tile checks its reader's (DashboardTiles). Their texts are in the reader's language
 * (DashboardTexts).
 */
final readonly class Dashboards
{
    public function __construct(
        private DashboardRepository $repository,
        private AccessCheckerInterface $access,
        private DashboardTexts $texts,
        #[Target('localizedNavigation')]
        private WorkspaceNavigationInterface $navigation,
        private PersonalDashboards $personal,
        private SharedDashboards $shared,
    ) {
    }

    /**
     * @return array<string, DashboardDefinition> by name, sorted on their label
     */
    public function visible(): array
    {
        $visible = [];
        foreach ($this->repository->all() as $dashboard) {
            $definition = $this->definition($dashboard);
            if ($this->mayOpen($definition)) {
                $visible[$dashboard->name] = $this->texts->localized($dashboard->name, $definition);
            }
        }
        uasort($visible, static fn (DashboardDefinition $a, DashboardDefinition $b): int => strcasecmp($a->label, $b->label));

        return $visible;
    }

    /**
     * The dashboard at /d/<name>: the workspace's of that name, or the member's of that id, the
     * reader's own or shared with them. Null
     * when there is none, or none for this reader: which of the two is not told.
     */
    public function open(string $name): ?DashboardDefinition
    {
        $dashboard = $this->find($name);
        $definition = null === $dashboard ? null : $this->definition($dashboard);

        return null === $definition || Dashboard::isPersonal($name) ? $definition : $this->texts->localized($name, $definition);
    }

    /**
     * The one open() reads, as it is kept: its source says more than its page, and is not for the
     * reader to see (DashboardCopy).
     */
    public function find(string $name): ?Dashboard
    {
        if (Dashboard::isPersonal($name)) {
            return $this->personal->find($name) ?? $this->shared->find($name);
        }
        $dashboard = $this->repository->find($name);

        return null !== $dashboard && $this->mayOpen($this->definition($dashboard)) ? $dashboard : null;
    }

    /**
     * The visible ones as the navigation arranges them: its sections in their order, those with
     * none left out, then the dashboards in no section.
     *
     * @return list<DashboardSection>
     */
    public function sections(): array
    {
        $visible = $this->visible();
        $names = [];
        foreach ($this->repository->all() as $dashboard) {
            $names[$dashboard->id] = $dashboard->name;
        }
        $sections = [];
        $others = $visible;
        foreach ($this->navigation->sections() as $section) {
            $dashboards = [];
            foreach ($section->items as $item) {
                $name = NavigationItemKind::Dashboard === $item->kind ? $names[$item->targetId] ?? null : null;
                if (null !== $name && isset($visible[$name])) {
                    $dashboards[$name] = $visible[$name];
                    unset($others[$name]);
                }
            }
            if ([] !== $dashboards) {
                $sections[] = new DashboardSection($section->label, $dashboards);
            }
        }
        if ([] !== $others) {
            $sections[] = new DashboardSection(null, $others);
        }

        return $sections;
    }

    /**
     * What the dashboard's source says (DashboardYaml::saved()).
     */
    public function definition(Dashboard $dashboard): DashboardDefinition
    {
        return DashboardYaml::saved($dashboard);
    }

    private function mayOpen(DashboardDefinition $definition): bool
    {
        return null === $definition->roles
            || $this->access->canAdminister()
            || array_any($definition->roles, $this->access->holds(...));
    }
}
