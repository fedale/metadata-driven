<?php

declare(strict_types=1);

namespace App\Module\Record\Infrastructure\Dbal;

use App\Module\Record\Contract\Dto\RecordActivityPath;
use App\Module\Record\Contract\Event\RecordWriteAction;
use App\Module\Record\Domain\Activity\RecordActivity;
use App\Module\Record\Domain\Repository\RecordActivityLog;
use App\Shared\Database\WorkspaceScope;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Row-level security keeps every query in the current workspace; each also names it, for the
 * indexes. The workspace of a new line is the trigger's (core.set_workspace_id()). The same
 * connection as the records', so a line is part of its write's transaction.
 */
final class DbalRecordActivityLog implements RecordActivityLog
{
    private const string TABLE = 'core.record_activity';

    // Microseconds: two writes of one request keep their order.
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';

    public function __construct(private readonly Connection $connection)
    {
    }

    public function add(RecordActivity $activity): void
    {
        $this->connection->insert(self::TABLE, [
            'id' => $activity->id,
            'object_id' => $activity->objectId,
            'object_name' => $activity->objectName,
            'record_id' => $activity->recordId,
            'action' => $activity->action->value,
            'changed_at' => $activity->changedAt->format(self::TIME_FORMAT),
            'actor' => null === $activity->actor ? null : mb_substr(mb_strtolower($activity->actor), 0, 180),
            'path' => $activity->path->value,
            'path_ref' => null === $activity->pathRef ? null : mb_substr($activity->pathRef, 0, 200),
            'path_label' => null === $activity->pathLabel ? null : mb_substr($activity->pathLabel, 0, 200),
            'changes' => json_encode($activity->changes, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION),
        ]);
    }

    public function ofRecord(string $objectId, string $recordId, int $limit = 50, int $offset = 0): array
    {
        $rows = $this->connection->fetchAllAssociative(
            \sprintf(
                'SELECT * FROM %s WHERE workspace_id = %s AND object_id = :object AND record_id = :record ORDER BY changed_at DESC, id DESC LIMIT %d OFFSET %d',
                self::TABLE,
                WorkspaceScope::CURRENT,
                max(1, $limit),
                max(0, $offset),
            ),
            ['object' => $objectId, 'record' => $recordId],
        );

        return array_map(self::activity(...), $rows);
    }

    public function deletions(string $objectId, array $recordIds): array
    {
        if ([] === $recordIds) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            \sprintf(
                "SELECT DISTINCT ON (record_id) * FROM %s WHERE workspace_id = %s AND object_id = :object AND record_id IN (:records) AND action = '%s' ORDER BY record_id, changed_at DESC, id DESC",
                self::TABLE,
                WorkspaceScope::CURRENT,
                RecordWriteAction::Delete->value,
            ),
            ['object' => $objectId, 'records' => $recordIds],
            ['records' => ArrayParameterType::STRING],
        );
        $deletions = [];
        foreach ($rows as $row) {
            $activity = self::activity($row);
            $deletions[$activity->recordId] = $activity;
        }

        return $deletions;
    }

    public function deleteOlderThan(\DateTimeImmutable $before): int
    {
        return (int) $this->connection->executeStatement(
            \sprintf('DELETE FROM %s WHERE workspace_id = %s AND changed_at < :before', self::TABLE, WorkspaceScope::CURRENT),
            ['before' => $before],
            ['before' => Types::DATETIME_IMMUTABLE],
        );
    }

    public function deleteForObject(string $objectId): int
    {
        return (int) $this->connection->executeStatement(
            \sprintf('DELETE FROM %s WHERE workspace_id = %s AND object_id = :object', self::TABLE, WorkspaceScope::CURRENT),
            ['object' => $objectId],
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function activity(array $row): RecordActivity
    {
        $changes = [];
        $decoded = json_decode(self::string($row['changes']), true, flags: \JSON_THROW_ON_ERROR);
        foreach (\is_array($decoded) ? $decoded : [] as $change) {
            if (\is_array($change)) {
                $changes[] = array_combine(array_map(strval(...), array_keys($change)), array_values($change));
            }
        }

        return new RecordActivity(
            self::string($row['id']),
            self::string($row['object_id']),
            self::string($row['object_name']),
            self::string($row['record_id']),
            RecordWriteAction::from(self::string($row['action'])),
            new \DateTimeImmutable(self::string($row['changed_at'])),
            self::nullable($row['actor']),
            RecordActivityPath::from(self::string($row['path'])),
            self::nullable($row['path_ref']),
            self::nullable($row['path_label']),
            $changes,
        );
    }

    private static function string(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    private static function nullable(mixed $value): ?string
    {
        return null === $value ? null : self::string($value);
    }
}
