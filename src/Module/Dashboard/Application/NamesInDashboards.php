<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Access\Contract\Event\RoleRenamed;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Model\FieldPath;
use App\Module\Dashboard\Domain\Model\PageFilter;
use App\Module\Dashboard\Domain\Model\TileDefinition;
use App\Module\Dashboard\Domain\Repository\DashboardRepository;
use App\Module\Dashboard\Domain\Repository\PersonalDashboardRepository;
use App\Module\Metadata\Contract\MetadataDependentInterface;
use App\Shared\Message\Message;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Yaml\Exception\ParseException;

/**
 * The dashboards of the workspace, for the lifecycle of what they name: an object or a field they
 * show can't be archived; a renamed object, field or role is renamed in them, in the same
 * transaction. A source is only written again when it names the old name: its comments are then
 * lost, as a form's are.
 *
 * A deleted role stays in the list of a dashboard: taken out, the last one would leave a dashboard
 * open to every member.
 *
 * The members' own dashboards follow the renames too, and nobody is told: whoever changes the model
 * does not know of them. For the same reason they hold no archiving back: their tiles are then not
 * available.
 */
final class NamesInDashboards implements MetadataDependentInterface
{
    public function __construct(
        private readonly DashboardRepository $repository,
        private readonly PersonalDashboardRepository $personal,
        private readonly Dashboards $dashboards,
        private readonly DashboardFields $fields,
    ) {
    }

    public function usesOfObject(string $objectName): array
    {
        return $this->uses(
            static fn (TileDefinition $tile): bool => $objectName === $tile->object,
            static fn (PageFilter $filter): bool => $objectName === $filter->object || isset($filter->fields[$objectName]),
        );
    }

    public function usesOfField(string $objectName, string $fieldName): array
    {
        $names = fn (string $object, FieldPath $path): bool => ($objectName === $object && $fieldName === ($path->via ?? $path->field))
            || (null !== $path->via && $fieldName === $path->field && $objectName === $this->fields->target($object, $path->via));

        return $this->uses(
            static fn (TileDefinition $tile): bool => array_any($tile->paths(), static fn (FieldPath $path): bool => $names($tile->object, $path)),
            static fn (PageFilter $filter): bool => array_any($filter->fields, static fn (string $path, string $object): bool => $names($object, FieldPath::parse($path))),
        );
    }

    public function objectRenamed(string $oldName, string $newName): array
    {
        return $this->rewrite(static fn (array $data): array => DashboardNames::map(
            $data,
            static fn (string $object): string => $oldName === $object ? $newName : $object,
            static fn (string $object, string $field): string => $field,
            static fn (): ?string => null,
        ));
    }

    public function fieldRenamed(string $objectName, string $oldName, string $newName): array
    {
        return $this->rewrite(fn (array $data): array => DashboardNames::map(
            $data,
            static fn (string $object): string => $object,
            static fn (string $object, string $field): string => $objectName === $object && $oldName === $field ? $newName : $field,
            // The relation itself may be the field renamed: known by its new name by now.
            fn (string $object, string $relation): ?string => $this->fields->target($object, $relation) ?? ($objectName === $object && $oldName === $relation ? $this->fields->target($object, $newName) : null),
        ));
    }

    #[AsEventListener]
    public function onRoleRenamed(RoleRenamed $event): void
    {
        $this->rewrite(static fn (array $data): array => DashboardNames::renameRole($data, $event->role, $event->newName));
    }

    /**
     * @param \Closure(TileDefinition): bool $tiles
     * @param \Closure(PageFilter): bool     $filters
     *
     * @return list<Message>
     */
    private function uses(\Closure $tiles, \Closure $filters): array
    {
        $uses = [];
        foreach ($this->repository->all() as $dashboard) {
            $definition = $this->dashboards->definition($dashboard);
            $labels = [
                ...array_map(static fn (PageFilter $filter): string => $filter->label, array_filter($definition->filters, $filters)),
                ...array_map(static fn (TileDefinition $tile): string => $tile->label, array_filter($definition->tiles, $tiles)),
            ];
            if ([] !== $labels) {
                $uses[] = new Message('dashboard.uses', 'dashboard "%dashboard%" (%tiles%)', ['dashboard' => $dashboard->name, 'tiles' => implode(', ', $labels)]);
            }
        }

        return $uses;
    }

    /**
     * @param \Closure(array<mixed>): array<mixed> $rewrite
     *
     * @return list<Message>
     */
    private function rewrite(\Closure $rewrite): array
    {
        $rewritten = [];
        foreach ($this->repository->all() as $dashboard) {
            $source = self::rewritten($dashboard, $rewrite);
            if ($source !== $dashboard->source) {
                $this->repository->save($dashboard->withSource($source));
                $rewritten[] = new Message('dashboard.rewritten', 'dashboard "%dashboard%"', ['dashboard' => $dashboard->name]);
            }
        }
        foreach ($this->personal->all() as $dashboard) {
            $source = self::rewritten($dashboard, $rewrite);
            if ($source !== $dashboard->source) {
                $this->personal->save($dashboard->withSource($source));
            }
        }

        return $rewritten;
    }

    /**
     * @param \Closure(array<mixed>): array<mixed> $rewrite
     */
    private static function rewritten(Dashboard $dashboard, \Closure $rewrite): string
    {
        try {
            $data = DashboardYaml::parse($dashboard->source);
        } catch (ParseException) {
            return $dashboard->source;
        }
        $changed = \is_array($data) ? $rewrite($data) : $data;

        return !\is_array($changed) || $changed === $data ? $dashboard->source : DashboardYaml::dump($changed);
    }
}
