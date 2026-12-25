<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Dashboard\Domain\Exception\InvalidDashboard;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Model\DashboardDefinition;
use App\Module\Dashboard\Domain\Model\FieldPath;
use App\Module\Dashboard\Domain\Model\FilterType;
use App\Module\Dashboard\Domain\Model\PageFilter;
use App\Module\Dashboard\Domain\Model\TileDefinition;
use App\Module\Dashboard\Domain\Repository\DashboardRepository;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\Exception\InvalidRecordSearch;
use App\Module\Rule\Contract\RuleVariablesInterface;
use App\Module\Rule\Contract\VariableDefinition;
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
        private MetadataRegistryInterface $metadata,
        private WorkspaceRolesInterface $roles,
        private RuleVariablesInterface $variables,
        private DashboardTiles $tiles,
        private DashboardFields $fields,
        private DashboardFilters $filters,
        private DashboardTranslations $translations,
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
        $this->verified($source);
        $changed = $dashboard->withSource($source);
        $this->translations->during($dashboard, $changed, fn () => $this->repository->save($changed), reworded: true);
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
        $this->verified($source);
        $changed = $dashboard->withSource($source)->named($name);
        $this->translations->during($dashboard, $changed, fn () => $this->repository->save($changed));
    }

    /**
     * What a source says, once it is one that could be saved.
     *
     * @throws InvalidDashboard
     */
    public function verified(string $source): DashboardDefinition
    {
        $definition = DashboardYaml::definition($source);
        $this->check($definition);

        return $definition;
    }

    public function delete(string $name): void
    {
        $dashboard = $this->repository->find($name);
        if (null !== $dashboard) {
            $this->translations->during($dashboard, null, fn () => $this->repository->delete($name));
        }
    }

    /**
     * @throws InvalidDashboard
     */
    private function check(DashboardDefinition $definition): void
    {
        $problems = [];
        $roles = $this->roles->roles();
        foreach ($definition->roles ?? [] as $role) {
            if (!\array_key_exists($role, $roles)) {
                $problems[] = new Message('dashboard.unknown_role', 'roles: there is no role "%role%" for the members of the workspace.', ['role' => $role]);
            }
        }
        $variables = array_map(static fn (VariableDefinition $variable): string => $variable->name, $this->variables->definitions());
        foreach ($definition->filters as $i => $filter) {
            $problems = [...$problems, ...$this->filterProblems($filter, 'filters.'.($i + 1))];
        }
        foreach ($definition->tiles as $i => $tile) {
            $problems = [...$problems, ...$this->tileProblems($tile, 'tiles.'.($i + 1), $variables)];
        }
        if ([] !== $problems) {
            throw new InvalidDashboard($problems);
        }
    }

    /**
     * @return list<Message>
     */
    private function filterProblems(PageFilter $filter, string $at): array
    {
        $problems = [];
        if (null !== $filter->object && !$this->metadata->hasObject($filter->object)) {
            $problems[] = new Message('dashboard.unknown_object', '%at%: there is no object "%object%".', ['at' => $at, 'object' => $filter->object]);
        }
        foreach ($filter->fields as $object => $name) {
            if (!$this->metadata->hasObject($object)) {
                $problems[] = new Message('dashboard.unknown_object', '%at%: there is no object "%object%".', ['at' => $at.'.fields', 'object' => $object]);
                continue;
            }
            $path = FieldPath::parse($name);
            $field = $this->fields->find($object, $path);
            if (null === $field) {
                $problems = [...$problems, ...$this->pathProblems($object, $path, $at.'.fields')];
                continue;
            }
            if (!match ($filter->type) {
                FilterType::Period => $this->fields->isDate($field),
                FilterType::Record => $filter->object === $field->relation()?->target,
                FilterType::Choice => [] !== $this->fields->choices($field),
            }) {
                $problems[] = match ($filter->type) {
                    FilterType::Period => new Message('dashboard.filter_no_date', '%at%: "%field%" is no date.', ['at' => $at.'.fields', 'field' => $name]),
                    FilterType::Record => new Message('dashboard.filter_no_relation', '%at%: "%field%" is no relation with "%object%".', ['at' => $at.'.fields', 'field' => $name, 'object' => (string) $filter->object]),
                    FilterType::Choice => new Message('dashboard.filter_no_choice', '%at%: "%field%" is no select, status or yes/no.', ['at' => $at.'.fields', 'field' => $name]),
                };
            }
        }
        if ([] === $problems && FilterType::Choice === $filter->type && null !== $filter->default && !isset($this->filters->choices($filter)[$filter->default])) {
            $problems[] = new Message('dashboard.one_of', '%at% must be one of: %choices%.', ['at' => $at.'.default', 'choices' => implode(', ', array_keys($this->filters->choices($filter)))]);
        }

        return $problems;
    }

    /**
     * @return list<Message> none when the field is there
     */
    private function pathProblems(string $object, FieldPath $path, string $at): array
    {
        $definition = $this->metadata->getObject($object);
        [$holder, $missing] = [$object, $path->via ?? $path->field];
        if (null !== $path->via && $definition->hasField($path->via)) {
            [$holder, $missing] = [$this->fields->target($object, $path->via), $path->field];
        }
        if (null === $holder) {
            return [new Message('dashboard.no_relation', '%at%: "%field%" of "%object%" is no relation: no field can be read through it.', ['at' => $at, 'field' => (string) $path->via, 'object' => $object])];
        }

        return null !== $this->fields->find($object, $path) ? [] : [new Message('dashboard.unknown_field', '%at%: "%object%" has no field "%field%".', ['at' => $at, 'object' => $holder, 'field' => $missing])];
    }

    /**
     * @param list<string> $variables
     *
     * @return list<Message>
     */
    private function tileProblems(TileDefinition $tile, string $at, array $variables): array
    {
        if (!$this->metadata->hasObject($tile->object)) {
            return [new Message('dashboard.unknown_object', '%at%: there is no object "%object%".', ['at' => $at, 'object' => $tile->object])];
        }
        $object = $this->metadata->getObject($tile->object);
        $problems = [];
        foreach ($tile->paths() as $path) {
            $problems = [...$problems, ...$this->pathProblems($tile->object, $path, $at)];
        }
        foreach ($tile->fields as $name) {
            if ($object->hasField($name) && \in_array($object->field($name)->type, DashboardTiles::NOT_SHOWN, true)) {
                $problems[] = new Message('dashboard.field_not_shown', '%at%: a dashboard does not show "%field%", a password or a file.', ['at' => $at, 'field' => $name]);
            }
        }
        foreach ($tile->filters as $filter) {
            foreach (array_diff($filter->variables(), $variables) as $variable) {
                $problems[] = new Message('dashboard.unknown_variable', '%at%: there is no variable "$%variable%"; the variables are %variables%.', ['at' => $at, 'variable' => $variable, 'variables' => implode(', ', array_map(static fn (string $name): string => '$'.$name, $variables))]);
            }
        }
        if ([] !== $problems) {
            return $problems;
        }
        // The rest (a sum of a text, a period on a number, a value of the wrong type) is for the
        // search to tell: the tile is read once.
        try {
            $this->tiles->read($tile);
        } catch (InvalidRecordSearch $e) {
            return [new Message('dashboard.tile_refused', '%at%: %reason%', ['at' => $at, 'reason' => $e->getMessage()])];
        } catch (TileUnavailable) {
            // A variable without a value for whoever saves: it may have one for the readers.
        }

        return [];
    }
}
