<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Dbal;

use App\Module\User\Domain\Model\Passkey;
use App\Module\User\Domain\Repository\PasskeyRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Uid\Uuid;

final class DbalPasskeyRepository implements PasskeyRepository
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function ofUser(Uuid $userId): array
    {
        return array_map(self::passkey(...), $this->connection->fetchAllAssociative(
            'SELECT * FROM core.app_user_passkey WHERE user_id = ? ORDER BY created_at, id',
            [$userId->toRfc4122()],
        ));
    }

    public function findByCredentialId(string $credentialId): ?Passkey
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM core.app_user_passkey WHERE credential_id = ?', [$credentialId]);

        return false === $row ? null : self::passkey($row);
    }

    public function ownerEmail(Passkey $passkey): ?string
    {
        $email = $this->connection->fetchOne('SELECT email FROM core.app_user WHERE id = ?', [$passkey->userId->toRfc4122()]);

        return \is_string($email) ? $email : null;
    }

    public function add(Passkey $passkey): bool
    {
        return 1 === $this->connection->executeStatement(
            'INSERT INTO core.app_user_passkey (id, user_id, credential_id, credential, name, created_at)
                VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT (credential_id) DO NOTHING',
            [$passkey->id->toRfc4122(), $passkey->userId->toRfc4122(), $passkey->credentialId, $passkey->credential, $passkey->name, $passkey->createdAt],
            [5 => Types::DATETIME_IMMUTABLE],
        );
    }

    public function recordUse(Uuid $id, string $credential, \DateTimeImmutable $at): void
    {
        $this->connection->executeStatement(
            'UPDATE core.app_user_passkey SET credential = ?, last_used_at = ? WHERE id = ?',
            [$credential, $at, $id->toRfc4122()],
            [1 => Types::DATETIME_IMMUTABLE],
        );
    }

    public function rename(Uuid $userId, Uuid $id, string $name): bool
    {
        return 1 === $this->connection->executeStatement(
            'UPDATE core.app_user_passkey SET name = ? WHERE id = ? AND user_id = ?',
            [$name, $id->toRfc4122(), $userId->toRfc4122()],
        );
    }

    public function remove(Uuid $userId, Uuid $id): bool
    {
        return 1 === $this->connection->executeStatement(
            'DELETE FROM core.app_user_passkey WHERE id = ? AND user_id = ?',
            [$id->toRfc4122(), $userId->toRfc4122()],
        );
    }

    public function removeAllOf(Uuid $userId): void
    {
        $this->connection->executeStatement('DELETE FROM core.app_user_passkey WHERE user_id = ?', [$userId->toRfc4122()]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function passkey(array $row): Passkey
    {
        $text = static fn (string $column): string => \is_string($row[$column] ?? null) ? $row[$column] : '';

        return new Passkey(
            Uuid::fromString($text('id')),
            Uuid::fromString($text('user_id')),
            $text('credential_id'),
            $text('credential'),
            $text('name'),
            new \DateTimeImmutable($text('created_at')),
            '' === $text('last_used_at') ? null : new \DateTimeImmutable($text('last_used_at')),
        );
    }
}
