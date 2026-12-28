<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Block\Contract\DashboardNamesInterface;
use App\Module\Dashboard\Domain\Exception\InvalidDashboard;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Model\DashboardDefinition;
use App\Module\Dashboard\Domain\Repository\DashboardRepository;
use App\Shared\Message\Message;
use Symfony\Component\Uid\Uuid;

/**
 * Writes the dashboards of the workspace, checked against its model and its roles. Whether the
 * user may is their caller's to check (admin.metadata).
 */
final readonly class DashboardAdministration
{
    /** The page that creates one is at /admin/dashboards/new. */
    private const string RESERVED_NAME = 'new';

    public function __construct(
        private DashboardRepository $repository,
        private DashboardCheck $check,
        private DashboardTranslations $translations,
        private DashboardNamesInterface $blocks,
    ) {
    }

    /**
     * @return list<Dashboard> by name
     */
    public function all(): array
    {
        return $this->repository->all();
    }

    public function find(string $name): ?Dashboard
    {
        return $this->repository->find($name);
    }

    public static function isReserved(string $name): bool
    {
        return self::RESERVED_NAME === $name;
    }

    /** Whether a new dashboard may have the name, whose shape is right. */
    public function isFree(string $name): bool
    {
        return !self::isReserved($name) && null === $this->repository->find($name);
    }

    /** A free name like the one given: itself, or with a number after it. */
    public function freeName(string $like): string
    {
        $base = substr($like, 0, Dashboard::MAX_NAME_LENGTH - 4);
        for ($free = $base, $i = 2; !$this->isFree($free); ++$i) {
            $free = $base.'_'.$i;
        }

        return $free;
    }

    /**
     * @return string its id
     *
     * @throws InvalidDashboard
     */
    public function create(string $name, string $source): string
    {
        $this->assertName($name);
        $this->verified($source);
        $now = new \DateTimeImmutable();
        $dashboard = new Dashboard(Uuid::v7()->toRfc4122(), $name, $source, $now, $now);
        $this->repository->save($dashboard);

        return $dashboard->id;
    }

    /**
     * @throws InvalidDashboard
     */
    private function assertName(string $name): void
    {
        if (1 !== preg_match('/^'.Dashboard::NAME.'$/D', $name) || \strlen($name) > Dashboard::MAX_NAME_LENGTH) {
            throw new InvalidDashboard([new Message('dashboard.name', 'A name has lowercase letters, digits and underscores, starts with a letter and is at most %max% characters long.', ['max' => Dashboard::MAX_NAME_LENGTH])], ofName: true);
        }
        if (self::isReserved($name)) {
            throw new InvalidDashboard([new Message('dashboard.name_reserved', '"%name%" can\'t be the name of a dashboard.', ['name' => $name])], ofName: true);
        }
        if (null !== $this->repository->find($name)) {
            throw new InvalidDashboard([new Message('dashboard.exists', 'A dashboard named "%name%" already exists.', ['name' => $name])], ofName: true);
        }
    }

    /**
     * @throws InvalidDashboard
     */
    public function update(Dashboard $dashboard, string $source): void
    {
        $definition = $this->verified($source);
        $changed = $dashboard->withSource($source);
        $this->translations->during($dashboard, $changed, fn () => $this->write($dashboard, $changed, $definition), reworded: true);
    }

    /**
     * Another definition altogether, a package's new version, under another name if it differs.
     *
     * @throws InvalidDashboard
     */
    public function replace(Dashboard $dashboard, string $name, string $source): void
    {
        if ($name !== $dashboard->name) {
            $this->assertName($name);
        }
        $definition = $this->verified($source);
        $changed = $dashboard->withSource($source)->named($name);
        $this->translations->during($dashboard, $changed, fn () => $this->write($dashboard, $changed, $definition));
    }

    /** With the blocks that show its tiles, by their labels. */
    private function write(Dashboard $old, Dashboard $new, DashboardDefinition $definition): void
    {
        $this->repository->save($new);
        $before = array_column(DashboardYaml::saved($old)->tiles, 'label');
        $after = array_column($definition->tiles, 'label');
        $tiles = [];
        // Another label in the same place, neither of the two anywhere else: the same tile.
        foreach (\count($before) === \count($after) ? $before : [] as $i => $label) {
            if (!\in_array($label, $after, true) && !\in_array($after[$i], $before, true)) {
                $tiles[$label] = $after[$i];
            }
        }
        $this->blocks->dashboardChanged($old->name, $new->name, $tiles);
    }

    /**
     * What a source says, once it is one that could be saved.
     *
     * @throws InvalidDashboard
     */
    public function verified(string $source): DashboardDefinition
    {
        return $this->check->verified($source);
    }

    public function delete(string $name): void
    {
        $dashboard = $this->repository->find($name);
        if (null !== $dashboard) {
            $this->translations->during($dashboard, null, fn () => $this->repository->delete($name));
        }
    }
}
