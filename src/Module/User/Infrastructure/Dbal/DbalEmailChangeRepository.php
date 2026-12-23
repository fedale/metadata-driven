<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Dbal;

use App\Module\User\Domain\Repository\EmailChangeRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Uid\Uuid;

final class DbalEmailChangeRepository implements EmailChangeRepository
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function replace(Uuid $userId, string $newEmail, string $tokenHash, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt): void
    {
        $this->connection->transactional(function (Connection $connection) use ($userId, $newEmail, $tokenHash, $createdAt, $expiresAt): void {
            $connection->executeStatement('DELETE FROM core.app_user_email_change WHERE user_id = ? AND used_at IS NULL', [$userId->toRfc4122()]);
            $connection->insert('core.app_user_email_change', [
                'id' => Uuid::v7()->toRfc4122(),
                'user_id' => $userId->toRfc4122(),
                'new_email' => $newEmail,
                'token_hash' => $tokenHash,
                'created_at' => $createdAt,
                'expires_at' => $expiresAt,
            ], [
                'created_at' => Types::DATETIME_IMMUTABLE,
                'expires_at' => Types::DATETIME_IMMUTABLE,
            ]);
        });
    }

    public function cancel(Uuid $userId): void
    {
        $this->connection->executeStatement('DELETE FROM core.app_user_email_change WHERE user_id = ? AND used_at IS NULL', [$userId->toRfc4122()]);
    }

    public function pending(string $tokenHash, \DateTimeImmutable $now): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT u.email, c.new_email FROM core.app_user_email_change c JOIN core.app_user u ON u.id = c.user_id WHERE c.token_hash = :hash AND c.used_at IS NULL AND c.expires_at > :now',
            ['hash' => $tokenHash, 'now' => $now],
            ['now' => Types::DATETIME_IMMUTABLE],
        );
        if (false === $row || !\is_string($row['email']) || !\is_string($row['new_email'])) {
            return null;
        }

        return ['email' => $row['email'], 'new_email' => $row['new_email']];
    }

    public function use(string $tokenHash, \DateTimeImmutable $now): bool
    {
        // One statement: of two requests with the same link, one only finds it unused.
        return 1 === $this->connection->executeStatement(
            'UPDATE core.app_user_email_change SET used_at = :now WHERE token_hash = :hash AND used_at IS NULL AND expires_at > :now',
            ['hash' => $tokenHash, 'now' => $now],
            ['now' => Types::DATETIME_IMMUTABLE],
        );
    }
}
