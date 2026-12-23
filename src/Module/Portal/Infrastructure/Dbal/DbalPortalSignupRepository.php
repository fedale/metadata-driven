<?php

declare(strict_types=1);

namespace App\Module\Portal\Infrastructure\Dbal;

use App\Module\Portal\Domain\Model\PortalSignup;
use App\Module\Portal\Domain\Repository\PortalSignupRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Uid\Uuid;

/**
 * portal_signup, unqualified: the session's search_path finds it in the current workspace's data
 * schema.
 */
final class DbalPortalSignupRepository implements PortalSignupRepository
{
    private const string TABLE = 'portal_signup';

    public function __construct(private readonly Connection $connection)
    {
    }

    public function replace(PortalSignup $signup, string $tokenHash): void
    {
        $this->connection->executeStatement(
            'INSERT INTO '.self::TABLE.' (id, object, email, password_hash, data, token_hash, created_at, expires_at) VALUES (:id, :object, :email, :hash, :data, :token, :created, :expires)'
            .' ON CONFLICT (object, email) DO UPDATE SET id = EXCLUDED.id, password_hash = EXCLUDED.password_hash, data = EXCLUDED.data, token_hash = EXCLUDED.token_hash, created_at = EXCLUDED.created_at, expires_at = EXCLUDED.expires_at',
            [
                'id' => $signup->id->toRfc4122(),
                'object' => $signup->object,
                'email' => $signup->email,
                'hash' => $signup->passwordHash,
                'data' => $signup->data,
                'token' => $tokenHash,
                'created' => $signup->createdAt,
                'expires' => $signup->expiresAt,
            ],
            ['data' => Types::JSON, 'created' => Types::DATETIME_IMMUTABLE, 'expires' => Types::DATETIME_IMMUTABLE],
        );
    }

    public function pending(string $tokenHash, \DateTimeImmutable $now): ?PortalSignup
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM '.self::TABLE.' WHERE token_hash = :token AND expires_at > :now',
            ['token' => $tokenHash, 'now' => $now],
            ['now' => Types::DATETIME_IMMUTABLE],
        );
        if (false === $row) {
            return null;
        }
        \assert(\is_string($row['id']) && \is_string($row['object']) && \is_string($row['email']) && \is_string($row['password_hash']) && \is_string($row['data']) && \is_string($row['created_at']) && \is_string($row['expires_at']));
        $data = json_decode($row['data'], true);

        return new PortalSignup(
            Uuid::fromString($row['id']),
            $row['object'],
            $row['email'],
            $row['password_hash'],
            \is_array($data) ? $data : [],
            new \DateTimeImmutable($row['created_at']),
            new \DateTimeImmutable($row['expires_at']),
        );
    }

    public function take(PortalSignup $signup): bool
    {
        return 1 === $this->connection->executeStatement('DELETE FROM '.self::TABLE.' WHERE id = ?', [$signup->id->toRfc4122()]);
    }

    public function deleteExpired(\DateTimeImmutable $before): int
    {
        return (int) $this->connection->executeStatement(
            'DELETE FROM '.self::TABLE.' WHERE expires_at <= :before',
            ['before' => $before],
            ['before' => Types::DATETIME_IMMUTABLE],
        );
    }
}
