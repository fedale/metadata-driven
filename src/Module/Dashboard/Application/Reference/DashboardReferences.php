<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application\Reference;

use App\Module\Dashboard\Application\Dashboards;
use App\Module\Dashboard\Application\PersonalDashboards;
use App\Module\Dashboard\Application\SharedDashboards;
use App\Module\Dashboard\Domain\Repository\DashboardRepository;
use App\Module\Messaging\Contract\Dto\Reference;
use App\Module\Messaging\Contract\ReferenceKind;
use App\Module\Messaging\Contract\ReferenceProviderInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The dashboards a message names, for whoever may open them: the workspace's, the reader's own and
 * those shared with them.
 */
final readonly class DashboardReferences implements ReferenceProviderInterface
{
    public function __construct(
        private DashboardRepository $repository,
        private Dashboards $dashboards,
        private PersonalDashboards $personal,
        private SharedDashboards $shared,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function kind(): ReferenceKind
    {
        return ReferenceKind::Dashboard;
    }

    public function search(string $term, int $limit, ?string $within = null): array
    {
        return \array_slice(array_values(array_filter($this->all(), static fn (Reference $dashboard): bool => '' === $term || false !== mb_stripos($dashboard->name, $term))), 0, $limit);
    }

    public function named(array $ids): array
    {
        return array_intersect_key($this->all(), array_flip($ids));
    }

    /**
     * @return array<string, Reference> by id
     */
    private function all(): array
    {
        // The workspace's are read by name, and may be renamed: a message keeps their id.
        $ids = [];
        foreach ($this->repository->all() as $dashboard) {
            $ids[$dashboard->name] = $dashboard->id;
        }
        $all = [];
        foreach ([...$this->dashboards->visible(), ...$this->personal->all(), ...$this->shared->all()] as $name => $definition) {
            $id = $ids[$name] ?? $name;
            $all[$id] = new Reference(ReferenceKind::Dashboard, $id, $definition->label, url: $this->urls->generate('dashboard_show', ['name' => $name]));
        }

        return $all;
    }
}
