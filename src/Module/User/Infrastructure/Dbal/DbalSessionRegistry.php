<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Dbal;

use App\Module\User\Application\Session\SessionRecord;
use App\Module\User\Application\Session\SessionRegistry;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * The sessions' registry in PostgreSQL: core.app_user_session. Global like the accounts, and with no
 * row-level security: an account's list holds its sessions of every workspace.
 */
final class DbalSessionRegistry implements SessionRegistry
{
    private const string COLUMNS = 'id, user_id, workspace_id, created_at, last_seen_at, active_until, revoked_at, remember_me_series, ip, user_agent';

    public function __construct(private readonly Connection $connection)
    {
    }

    public function start(SessionRecord $session): void
    {
        $this->connection->insert('core.app_user_session', [
            'id' => $session->id,
            'user_id' => $session->userId,
            'workspace_id' => $session->workspaceId,
            'created_at' => $session->createdAt,
            'last_seen_at' => $session->lastSeenAt,
            'active_until' => $session->activeUntil,
            'revoked_at' => $session->revokedAt,
            'remember_me_series' => $session->rememberMeSeries,
            'ip' => $session->ip,
            'user_agent' => $session->userAgent,
        ], [
            'created_at' => Types::DATETIME_IMMUTABLE,
            'last_seen_at' => Types::DATETIME_IMMUTABLE,
            'active_until' => Types::DATETIME_IMMUTABLE,
            'revoked_at' => Types::DATETIME_IMMUTABLE,
        ]);
    }

    public function find(string $id): ?SessionRecord
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM core.app_user_session WHERE id = ?', [$id]);

        return false === $row ? null : self::record($row);
    }

    public function findByRememberMeSeries(string $series): ?SessionRecord
    {
        $row = $this->connection->fetchAssociative('SELECT '.self::COLUMNS.' FROM core.app_user_session WHERE remember_me_series = ?', [$series]);

        return false === $row ? null : self::record($row);
    }

    public function attachRememberMe(string $id, string $series): void
    {
        // A series belongs to one session: a record of before keeping it lets it go.
        $this->connection->executeStatement('UPDATE core.app_user_session SET remember_me_series = NULL WHERE remember_me_series = ? AND id <> ?', [$series, $id]);
        $this->connection->executeStatement('UPDATE core.app_user_session SET remember_me_series = ? WHERE id = ?', [$series, $id]);
    }

    public function touch(string $id, \DateTimeImmutable $seenAt, \DateTimeImmutable $activeUntil): void
    {
        $this->connection->executeStatement(
            'UPDATE core.app_user_session SET last_seen_at = GREATEST(last_seen_at, :seen), active_until = GREATEST(active_until, :until) WHERE id = :id AND revoked_at IS NULL',
            ['id' => $id, 'seen' => $seenAt, 'until' => $activeUntil],
            ['seen' => Types::DATETIME_IMMUTABLE, 'until' => Types::DATETIME_IMMUTABLE],
        );
    }

    public function activeFor(string $userId, \DateTimeImmutable $now): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.self::COLUMNS.' FROM core.app_user_session WHERE user_id = :user AND revoked_at IS NULL AND active_until > :now ORDER BY last_seen_at DESC, id',
            ['user' => $userId, 'now' => $now],
            ['now' => Types::DATETIME_IMMUTABLE],
        );

        return array_map(self::record(...), $rows);
    }

    public function revoke(string $id, \DateTimeImmutable $at): array
    {
        return $this->revokeWhere('id = :id', ['id' => $id], $at);
    }

    public function revokeAllExcept(string $userId, ?string $keepId, \DateTimeImmutable $at): array
    {
        return null === $keepId
            ? $this->revokeWhere('user_id = :user', ['user' => $userId], $at)
            : $this->revokeWhere('user_id = :user AND id <> :keep', ['user' => $userId, 'keep' => $keepId], $at);
    }

    public function revokeInWorkspace(string $userId, string $workspaceId, \DateTimeImmutable $at): array
    {
        return $this->revokeWhere('user_id = :user AND workspace_id = :workspace', ['user' => $userId, 'workspace' => $workspaceId], $at);
    }

    public function purge(\DateTimeImmutable $before): int
    {
        return (int) $this->connection->executeStatement(
            'DELETE FROM core.app_user_session WHERE revoked_at < :before OR active_until < :before',
            ['before' => $before],
            ['before' => Types::DATETIME_IMMUTABLE],
        );
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return list<string> the remember-me series of the sessions revoked
     */
    private function revokeWhere(string $condition, array $parameters, \DateTimeImmutable $at): array
    {
        // One statement: what it returns is what it revoked, whatever runs at the same time.
        $series = $this->connection->fetchFirstColumn(
            'UPDATE core.app_user_session SET revoked_at = :at WHERE '.$condition.' AND revoked_at IS NULL RETURNING remember_me_series',
            [...$parameters, 'at' => $at],
            ['at' => Types::DATETIME_IMMUTABLE],
        );

        return array_values(array_filter($series, static fn (mixed $one): bool => \is_string($one) && '' !== $one));
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function record(array $row): SessionRecord
    {
        return new SessionRecord(
            self::text($row['id']),
            self::text($row['user_id']),
            self::nullableText($row['workspace_id']),
            self::date($row['created_at']),
            self::date($row['last_seen_at']),
            self::date($row['active_until']),
            null === $row['revoked_at'] ? null : self::date($row['revoked_at']),
            self::nullableText($row['remember_me_series']),
            self::nullableText($row['ip']),
            self::nullableText($row['user_agent']),
        );
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : throw new \UnexpectedValueException('A session\'s column is not text.');
    }

    private static function nullableText(mixed $value): ?string
    {
        return null === $value ? null : self::text($value);
    }

    private static function date(mixed $value): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::text($value));
    }
}
