<?php

declare(strict_types=1);

namespace App\Module\Metadata\Infrastructure\Dbal;

use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemKind;
use App\Module\Metadata\Domain\Repository\NavigationRepository;
use App\Shared\Database\WorkspaceScope;
use Doctrine\DBAL\Connection;

/**
 * Row-level security keeps every query in the current workspace; each names it too, for the
 * indexes. The workspace of a new row is the trigger's (core.set_workspace_id()).
 */
final class DbalNavigationRepository implements NavigationRepository
{
    private const string MINE = 'workspace_id = '.WorkspaceScope::CURRENT;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function sections(): array
    {
        return array_map(
            static fn (array $row): array => ['id' => self::string($row['id']), 'name' => self::string($row['name']), 'label' => self::string($row['label'])],
            $this->connection->fetchAllAssociative('SELECT id, name, label FROM core.metadata_navigation_section WHERE '.self::MINE.' ORDER BY position, name'),
        );
    }

    public function items(): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT i.id, i.section_id, i.object_id, i.form_id, i.view_id, i.dashboard_id FROM core.metadata_navigation_item i'
            .' JOIN core.metadata_navigation_section s ON s.id = i.section_id'
            .' WHERE i.'.self::MINE.' ORDER BY s.position, s.name, i.position, i.id',
        );

        return array_map(static function (array $row): array {
            [$kind, $target] = match (true) {
                null !== $row['object_id'] => [NavigationItemKind::Object, $row['object_id']],
                null !== $row['form_id'] => [NavigationItemKind::Form, $row['form_id']],
                null !== $row['dashboard_id'] => [NavigationItemKind::Dashboard, $row['dashboard_id']],
                default => [NavigationItemKind::View, $row['view_id']],
            };

            return ['id' => self::string($row['id']), 'section' => self::string($row['section_id']), 'kind' => $kind, 'target' => self::string($target)];
        }, $rows);
    }

    public function hidden(): array
    {
        return array_map(self::string(...), $this->connection->fetchFirstColumn('SELECT object_id FROM core.metadata_navigation_hidden WHERE '.self::MINE.' ORDER BY object_id'));
    }

    public function insertSection(string $id, string $name, string $label, int $position): void
    {
        $this->connection->insert('core.metadata_navigation_section', ['id' => $id, 'name' => $name, 'label' => $label, 'position' => $position]);
    }

    public function relabelSection(string $id, string $label): void
    {
        $this->connection->executeStatement('UPDATE core.metadata_navigation_section SET label = :label WHERE '.self::MINE.' AND id = :id', ['label' => $label, 'id' => $id]);
    }

    public function renameSection(string $id, string $name): void
    {
        $this->connection->executeStatement('UPDATE core.metadata_navigation_section SET name = :name WHERE '.self::MINE.' AND id = :id', ['name' => $name, 'id' => $id]);
    }

    public function deleteSection(string $id): void
    {
        // Its items go with it (ON DELETE CASCADE).
        $this->connection->executeStatement('DELETE FROM core.metadata_navigation_section WHERE '.self::MINE.' AND id = :id', ['id' => $id]);
    }

    public function orderSections(array $ids): void
    {
        $this->connection->transactional(function () use ($ids): void {
            foreach ($ids as $position => $id) {
                $this->connection->executeStatement('UPDATE core.metadata_navigation_section SET position = :position WHERE '.self::MINE.' AND id = :id', ['position' => $position, 'id' => $id]);
            }
        });
    }

    public function insertItem(string $id, string $section, NavigationItemKind $kind, string $target, int $position): void
    {
        $this->connection->insert('core.metadata_navigation_item', ['id' => $id, 'section_id' => $section, $kind->value.'_id' => $target, 'position' => $position]);
    }

    public function deleteItem(string $id): void
    {
        $this->connection->executeStatement('DELETE FROM core.metadata_navigation_item WHERE '.self::MINE.' AND id = :id', ['id' => $id]);
    }

    public function orderItems(string $section, array $ids): void
    {
        $this->connection->transactional(function () use ($section, $ids): void {
            foreach ($ids as $position => $id) {
                $this->connection->executeStatement('UPDATE core.metadata_navigation_item SET section_id = :section, position = :position WHERE '.self::MINE.' AND id = :id', ['section' => $section, 'position' => $position, 'id' => $id]);
            }
        });
    }

    public function hide(string $objectId, bool $hidden): void
    {
        $hidden
            ? $this->connection->executeStatement('INSERT INTO core.metadata_navigation_hidden (object_id) VALUES (:id) ON CONFLICT DO NOTHING', ['id' => $objectId])
            : $this->connection->executeStatement('DELETE FROM core.metadata_navigation_hidden WHERE '.self::MINE.' AND object_id = :id', ['id' => $objectId]);
    }

    private static function string(mixed $value): string
    {
        return \is_string($value) ? $value : throw new \LogicException('A navigation column is not text.');
    }
}
