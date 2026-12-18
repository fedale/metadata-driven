<?php

declare(strict_types=1);

namespace App\Module\Metadata\Infrastructure\Dbal;

use App\Module\Metadata\Domain\Repository\ObjectGroupRepository;
use App\Shared\Database\WorkspaceScope;
use Doctrine\DBAL\Connection;

/**
 * Row-level security keeps every query in the current workspace; each names it too, for the
 * indexes. The workspace of a new row is the trigger's (core.set_workspace_id()).
 */
final class DbalObjectGroupRepository implements ObjectGroupRepository
{
    private const string MINE = 'workspace_id = '.WorkspaceScope::CURRENT;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function groups(): array
    {
        return array_map(
            static fn (array $row): array => ['id' => self::string($row['id']), 'name' => self::string($row['name']), 'label' => self::string($row['label'])],
            $this->connection->fetchAllAssociative('SELECT id, name, label FROM core.metadata_object_group WHERE '.self::MINE.' ORDER BY lower(label), name'),
        );
    }

    public function members(): array
    {
        $members = [];
        foreach ($this->connection->fetchAllAssociative('SELECT group_id, object_id FROM core.metadata_object_group_member WHERE '.self::MINE.' ORDER BY group_id, object_id') as $row) {
            $members[self::string($row['group_id'])][] = self::string($row['object_id']);
        }

        return $members;
    }

    public function insertGroup(string $id, string $name, string $label): void
    {
        $this->connection->insert('core.metadata_object_group', ['id' => $id, 'name' => $name, 'label' => $label]);
    }

    public function relabelGroup(string $id, string $label): void
    {
        $this->connection->executeStatement('UPDATE core.metadata_object_group SET label = :label WHERE '.self::MINE.' AND id = :id', ['label' => $label, 'id' => $id]);
    }

    public function deleteGroup(string $id): void
    {
        // Its members go with it (ON DELETE CASCADE).
        $this->connection->executeStatement('DELETE FROM core.metadata_object_group WHERE '.self::MINE.' AND id = :id', ['id' => $id]);
    }

    public function insertMember(string $groupId, string $objectId): void
    {
        $this->connection->insert('core.metadata_object_group_member', ['group_id' => $groupId, 'object_id' => $objectId]);
    }

    public function deleteMember(string $groupId, string $objectId): void
    {
        $this->connection->executeStatement('DELETE FROM core.metadata_object_group_member WHERE '.self::MINE.' AND group_id = :group AND object_id = :object', ['group' => $groupId, 'object' => $objectId]);
    }

    private static function string(mixed $value): string
    {
        return \is_string($value) ? $value : throw new \LogicException('A column of a group of objects is not text.');
    }
}
