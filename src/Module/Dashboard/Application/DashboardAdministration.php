<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Dashboard\Domain\Exception\InvalidDashboard;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Model\DashboardDefinition;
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

    /**
     * @throws InvalidDashboard
     */
    public function create(string $name, string $source): void
    {
        if (1 !== preg_match('/^'.Dashboard::NAME.'$/D', $name) || \strlen($name) > Dashboard::MAX_NAME_LENGTH) {
            throw new InvalidDashboard([new Message('dashboard.name', 'A name has lowercase letters, digits and underscores, starts with a letter and is at most %max% characters long.', ['max' => Dashboard::MAX_NAME_LENGTH])], ofName: true);
        }
        if (self::RESERVED_NAME === $name) {
            throw new InvalidDashboard([new Message('dashboard.name_reserved', '"%name%" can\'t be the name of a dashboard.', ['name' => $name])], ofName: true);
        }
        if (null !== $this->repository->find($name)) {
            throw new InvalidDashboard([new Message('dashboard.exists', 'A dashboard named "%name%" already exists.', ['name' => $name])], ofName: true);
        }
        $this->check(DashboardYaml::definition($source));
        $now = new \DateTimeImmutable();
        $this->repository->save(new Dashboard(Uuid::v7()->toRfc4122(), $name, $source, $now, $now));
    }

    /**
     * @throws InvalidDashboard
     */
    public function update(Dashboard $dashboard, string $source): void
    {
        $this->check(DashboardYaml::definition($source));
        $this->repository->save($dashboard->withSource($source));
    }

    public function delete(string $name): void
    {
        $this->repository->delete($name);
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
        foreach ($definition->tiles as $i => $tile) {
            $problems = [...$problems, ...$this->tileProblems($tile, 'tiles.'.($i + 1), $variables)];
        }
        if ([] !== $problems) {
            throw new InvalidDashboard($problems);
        }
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
        foreach ($tile->fieldNames() as $name) {
            if (!$object->hasField($name)) {
                $problems[] = new Message('dashboard.unknown_field', '%at%: "%object%" has no field "%field%".', ['at' => $at, 'object' => $tile->object, 'field' => $name]);
            }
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
