<?php

declare(strict_types=1);

namespace App\Module\Api\Infrastructure\Dbal;

use App\Module\Api\Domain\ApiKey;
use App\Module\Api\Domain\ApiKeyScope;
use App\Module\Api\Domain\ApiKeyStorage;
use App\Shared\Database\WorkspaceScope;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * core.api_key, the current workspace's rows (its id set by the trigger on insert).
 */
#[AsAlias(ApiKeyStorage::class)]
final readonly class DbalApiKeyStorage implements ApiKeyStorage
{
    private const string TABLE = 'core.api_key';

    private const string TIME_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function add(ApiKey $key, string $secretHash): void
    {
        $this->connection->insert(self::TABLE, [
            'id' => $key->id,
            'name' => $key->name,
            'role' => $key->role,
            'prefix' => $key->prefix,
            'secret_hash' => $secretHash,
            'created_by' => $key->createdBy,
            'created_at' => $key->createdAt->format(self::TIME_FORMAT),
            'expires_at' => $key->expiresAt?->format(self::TIME_FORMAT),
            'owner' => $key->owner,
            'scope' => $key->scope->value,
            'messages' => $key->messages,
        ], ['messages' => ParameterType::BOOLEAN]);
    }

    public function all(): array
    {
        $rows = $this->connection->fetchAllAssociative(\sprintf('SELECT * FROM %s WHERE workspace_id = %s ORDER BY created_at DESC, id DESC', self::TABLE, WorkspaceScope::CURRENT));

        return array_map(self::key(...), $rows);
    }

    public function ofOwner(string $owner): array
    {
        $rows = $this->connection->fetchAllAssociative(\sprintf('SELECT * FROM %s WHERE workspace_id = %s AND owner = ? ORDER BY created_at DESC, id DESC', self::TABLE, WorkspaceScope::CURRENT), [$owner]);

        return array_map(self::key(...), $rows);
    }

    public function deleteOfOwner(string $owner): int
    {
        return (int) $this->connection->executeStatement(\sprintf('DELETE FROM %s WHERE workspace_id = %s AND owner = ?', self::TABLE, WorkspaceScope::CURRENT), [$owner]);
    }

    public function revokeOfOwner(string $owner, \DateTimeImmutable $at): int
    {
        return (int) $this->connection->executeStatement(
            \sprintf('UPDATE %s SET revoked_at = ? WHERE workspace_id = %s AND owner = ? AND revoked_at IS NULL', self::TABLE, WorkspaceScope::CURRENT),
            [$at->format(self::TIME_FORMAT), $owner],
        );
    }

    public function revokeMadeBy(string $maker, \DateTimeImmutable $at): int
    {
        return (int) $this->connection->executeStatement(
            \sprintf('UPDATE %s SET revoked_at = ? WHERE workspace_id = %s AND created_by = ? AND owner IS NULL AND revoked_at IS NULL', self::TABLE, WorkspaceScope::CURRENT),
            [$at->format(self::TIME_FORMAT), $maker],
        );
    }

    public function find(string $id): ?ApiKey
    {
        $row = $this->connection->fetchAssociative(\sprintf('SELECT * FROM %s WHERE workspace_id = %s AND id = ?', self::TABLE, WorkspaceScope::CURRENT), [$id]);

        return false === $row ? null : self::key($row);
    }

    public function findByPrefix(string $prefix): ?array
    {
        $row = $this->connection->fetchAssociative(\sprintf('SELECT * FROM %s WHERE workspace_id = %s AND prefix = ?', self::TABLE, WorkspaceScope::CURRENT), [$prefix]);

        return false === $row ? null : [self::key($row), self::string($row['secret_hash'])];
    }

    public function revoke(string $id, \DateTimeImmutable $at): bool
    {
        return 1 === $this->connection->executeStatement(
            \sprintf('UPDATE %s SET revoked_at = ? WHERE workspace_id = %s AND id = ? AND revoked_at IS NULL', self::TABLE, WorkspaceScope::CURRENT),
            [$at->format(self::TIME_FORMAT), $id],
        );
    }

    public function touch(string $id, \DateTimeImmutable $at, ?string $ip): void
    {
        $this->connection->executeStatement(
            \sprintf('UPDATE %s SET last_used_at = :at, last_used_ip = :ip WHERE workspace_id = %s AND id = :id
             AND (last_used_at IS NULL OR last_used_at < CAST(:at AS TIMESTAMP) - INTERVAL \'1 minute\' OR last_used_ip IS DISTINCT FROM :ip)', self::TABLE, WorkspaceScope::CURRENT),
            ['at' => $at->format(self::TIME_FORMAT), 'ip' => $ip, 'id' => $id],
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function key(array $row): ApiKey
    {
        return new ApiKey(
            self::string($row['id']),
            self::string($row['name']),
            self::nullable($row['role']),
            self::string($row['prefix']),
            self::nullable($row['created_by']),
            new \DateTimeImmutable(self::string($row['created_at'])),
            self::time($row['expires_at']),
            self::time($row['last_used_at']),
            self::nullable($row['last_used_ip']),
            self::time($row['revoked_at']),
            self::nullable($row['owner']),
            ApiKeyScope::tryFrom(self::string($row['scope'])) ?? ApiKeyScope::Read,
            true === $row['messages'],
        );
    }

    private static function string(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    private static function nullable(mixed $value): ?string
    {
        return \is_scalar($value) ? (string) $value : null;
    }

    private static function time(mixed $value): ?\DateTimeImmutable
    {
        return \is_string($value) ? new \DateTimeImmutable($value) : null;
    }
}
