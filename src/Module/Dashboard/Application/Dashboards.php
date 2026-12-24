<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Dashboard\Domain\Exception\InvalidDashboard;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Model\DashboardDefinition;
use App\Module\Dashboard\Domain\Repository\DashboardRepository;

/**
 * The dashboards as their readers meet them: those of everyone, those of their roles, and all of
 * them for who manages the model. Seeing a dashboard gives no right on what its tiles show: each
 * tile checks its reader's (DashboardTiles).
 */
final readonly class Dashboards
{
    public function __construct(
        private DashboardRepository $repository,
        private AccessCheckerInterface $access,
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
                $visible[$dashboard->name] = $definition;
            }
        }
        uasort($visible, static fn (DashboardDefinition $a, DashboardDefinition $b): int => strcasecmp($a->label, $b->label));

        return $visible;
    }

    /**
     * Null when there is none, or none for this reader: which of the two is not told.
     */
    public function open(string $name): ?DashboardDefinition
    {
        $dashboard = $this->repository->find($name);
        $definition = null === $dashboard ? null : $this->definition($dashboard);

        return null !== $definition && $this->mayOpen($definition) ? $definition : null;
    }

    /**
     * What the dashboard's source says. A source is checked when it is saved; one that a later
     * version of the application no longer reads is empty, and open to no role.
     */
    public function definition(Dashboard $dashboard): DashboardDefinition
    {
        try {
            return DashboardYaml::definition($dashboard->source);
        } catch (InvalidDashboard) {
            return new DashboardDefinition($dashboard->name, null, [], []);
        }
    }

    private function mayOpen(DashboardDefinition $definition): bool
    {
        return null === $definition->roles
            || $this->access->canAdminister()
            || array_any($definition->roles, $this->access->holds(...));
    }
}
