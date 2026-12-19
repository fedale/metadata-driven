<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Dbal;

use App\Module\User\Domain\Repository\BackupCodeRepository;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final class DbalBackupCodeRepository implements BackupCodeRepository
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function replace(Uuid $userId, array $hashes): void
    {
        $this->connection->transactional(function (Connection $connection) use ($userId, $hashes): void {
            $connection->executeStatement('DELETE FROM core.app_user_backup_code WHERE user_id = ?', [$userId->toRfc4122()]);
            foreach ($hashes as $hash) {
                $connection->insert('core.app_user_backup_code', ['user_id' => $userId->toRfc4122(), 'code_hash' => $hash]);
            }
        });
    }

    public function use(Uuid $userId, string $hash): bool
    {
        // One statement: of two requests with the same code, one only deletes it.
        return 1 === $this->connection->executeStatement(
            'DELETE FROM core.app_user_backup_code WHERE user_id = ? AND code_hash = ?',
            [$userId->toRfc4122(), $hash],
        );
    }

    public function count(Uuid $userId): int
    {
        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM core.app_user_backup_code WHERE user_id = ?', [$userId->toRfc4122()]);

        return \is_int($count) ? $count : (int) (\is_string($count) ? $count : 0);
    }

    public function deleteAll(Uuid $userId): void
    {
        $this->connection->executeStatement('DELETE FROM core.app_user_backup_code WHERE user_id = ?', [$userId->toRfc4122()]);
    }
}
