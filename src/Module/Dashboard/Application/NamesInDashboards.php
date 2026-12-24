<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Access\Contract\Event\RoleRenamed;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Model\TileDefinition;
use App\Module\Dashboard\Domain\Repository\DashboardRepository;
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
 */
final class NamesInDashboards implements MetadataDependentInterface
{
    public function __construct(
        private readonly DashboardRepository $repository,
        private readonly Dashboards $dashboards,
    ) {
    }

    public function usesOfObject(string $objectName): array
    {
        return $this->uses(static fn (TileDefinition $tile): bool => $objectName === $tile->object);
    }

    public function usesOfField(string $objectName, string $fieldName): array
    {
        return $this->uses(static fn (TileDefinition $tile): bool => $objectName === $tile->object && \in_array($fieldName, $tile->fieldNames(), true));
    }

    public function objectRenamed(string $oldName, string $newName): array
    {
        return $this->rewrite(static fn (array $data): array => DashboardNames::map(
            $data,
            static fn (string $object): string => $oldName === $object ? $newName : $object,
            static fn (string $object, string $field): string => $field,
        ));
    }

    public function fieldRenamed(string $objectName, string $oldName, string $newName): array
    {
        return $this->rewrite(static fn (array $data): array => DashboardNames::map(
            $data,
            static fn (string $object): string => $object,
            static fn (string $object, string $field): string => $objectName === $object && $oldName === $field ? $newName : $field,
        ));
    }

    #[AsEventListener]
    public function onRoleRenamed(RoleRenamed $event): void
    {
        $this->rewrite(static fn (array $data): array => DashboardNames::renameRole($data, $event->role, $event->newName));
    }

    /**
     * @param \Closure(TileDefinition): bool $matches
     *
     * @return list<Message>
     */
    private function uses(\Closure $matches): array
    {
        $uses = [];
        foreach ($this->repository->all() as $dashboard) {
            $labels = array_map(static fn (TileDefinition $tile): string => $tile->label, array_filter($this->dashboards->definition($dashboard)->tiles, $matches));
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
