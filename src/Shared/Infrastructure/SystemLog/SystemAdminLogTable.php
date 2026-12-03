<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\SystemLog;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * core.system_admin_log: the lines of the system admins' log, written by
 * SystemAdminLogTableHandler, read on the console, deleted past their days by system-log:gc.
 */
final class SystemAdminLogTable
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @param array{id: string, slug: string}|null $workspace
     * @param array<string, mixed>                 $subject
     * @param array<string, mixed>                 $details
     * @param array<string, mixed>                 $source
     */
    public function insert(\DateTimeImmutable $at, string $actor, string $action, string $outcome, ?array $workspace, array $subject, array $details, array $source): void
    {
        $this->connection->insert('core.system_admin_log', [
            'at' => $at,
            'actor' => mb_substr($actor, 0, 180),
            'action' => mb_substr($action, 0, 100),
            'outcome' => $outcome,
            'workspace_id' => $workspace['id'] ?? null,
            'workspace_slug' => $workspace['slug'] ?? null,
            'subject' => $subject,
            'details' => $details,
            'source' => $source,
        ], [
            'at' => Types::DATETIMETZ_IMMUTABLE,
            'subject' => Types::JSON,
            'details' => Types::JSON,
            'source' => Types::JSON,
        ]);
    }

    /**
     * @return int the lines deleted
     */
    public function deleteOlderThan(\DateTimeImmutable $moment): int
    {
        return (int) $this->connection->executeStatement('DELETE FROM core.system_admin_log WHERE at < ?', [$moment], [Types::DATETIMETZ_IMMUTABLE]);
    }
}
