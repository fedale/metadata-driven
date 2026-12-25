<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Dashboard\Contract\Dto\DashboardSource;
use App\Module\Dashboard\Contract\Exception\InvalidDashboardSource;
use App\Module\Dashboard\Contract\WorkspaceDashboardsInterface;
use App\Module\Dashboard\Domain\Exception\InvalidDashboard;
use App\Module\Dashboard\Domain\Model\Dashboard;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Yaml\Exception\ParseException;

/**
 * The dashboards as the other modules handle them: through DashboardAdministration, as the
 * admin's pages.
 */
#[AsAlias(WorkspaceDashboardsInterface::class)]
final readonly class WorkspaceDashboards implements WorkspaceDashboardsInterface
{
    public function __construct(
        private DashboardAdministration $administration,
        private Dashboards $dashboards,
    ) {
    }

    public function all(): array
    {
        $all = [];
        foreach ($this->administration->all() as $dashboard) {
            $all[$dashboard->id] = new DashboardSource($dashboard->id, $dashboard->name, $this->dashboards->definition($dashboard)->label, self::data($dashboard));
        }

        return $all;
    }

    public function isReserved(string $name): bool
    {
        return DashboardAdministration::isReserved($name);
    }

    public function create(string $name, array $definition): string
    {
        try {
            return $this->administration->create($name, DashboardYaml::dump($definition));
        } catch (InvalidDashboard $e) {
            throw new InvalidDashboardSource($e->problems);
        }
    }

    public function save(string $id, string $name, array $definition): void
    {
        try {
            $this->administration->replace($this->find($id) ?? throw new \InvalidArgumentException(\sprintf('There is no dashboard %s.', $id)), $name, DashboardYaml::dump($definition));
        } catch (InvalidDashboard $e) {
            throw new InvalidDashboardSource($e->problems);
        }
    }

    public function delete(string $id): void
    {
        $dashboard = $this->find($id);
        if (null !== $dashboard) {
            $this->administration->delete($dashboard->name);
        }
    }

    private function find(string $id): ?Dashboard
    {
        return array_find($this->administration->all(), static fn (Dashboard $dashboard): bool => $id === $dashboard->id);
    }

    /**
     * @return array<string, mixed>
     */
    private static function data(Dashboard $dashboard): array
    {
        try {
            $data = DashboardYaml::parse($dashboard->source);
        } catch (ParseException) {
            $data = null;
        }
        // A source this version of the app no longer reads: as it is, which no package's equals.
        $data = \is_array($data) ? $data : ['source' => $dashboard->source];

        return array_combine(array_map(strval(...), array_keys($data)), array_values($data));
    }
}
