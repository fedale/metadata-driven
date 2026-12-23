<?php

declare(strict_types=1);

namespace App\Module\Portal\Infrastructure\Dbal;

use App\Module\Portal\Domain\Model\PortalIdentity;
use App\Module\Portal\Domain\Repository\PortalIdentityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Uid\Uuid;

/**
 * portal_identity, unqualified: found in the current workspace's data schema (search_path).
 */
final class DbalPortalIdentityRepository implements PortalIdentityRepository
{
    private const string TABLE = 'portal_identity';

    public function __construct(private readonly Connection $connection)
    {
    }

    public function find(Uuid $id): ?PortalIdentity
    {
        return $this->one('id = ?', [$id->toRfc4122()]);
    }

    public function findByEmail(string $object, string $email): ?PortalIdentity
    {
        return $this->one('object = ? AND email = ?', [$object, PortalIdentity::normalize($email)]);
    }

    public function findByRecord(string $object, string $recordId): ?PortalIdentity
    {
        return $this->one('object = ? AND record_id = ?', [$object, $recordId]);
    }

    public function findByRecords(string $object, array $recordIds): array
    {
        if ([] === $recordIds) {
            return [];
        }
        $identities = [];
        $rows = $this->connection->fetchAllAssociative(
            'SELECT * FROM '.self::TABLE.' WHERE object = :object AND record_id IN (:ids)',
            ['object' => $object, 'ids' => array_values(array_unique($recordIds))],
            ['ids' => ArrayParameterType::STRING],
        );
        foreach ($rows as $row) {
            $identity = self::hydrate($row);
            $identities[$identity->recordId] = $identity;
        }

        return $identities;
    }

    public function all(?string $object = null): array
    {
        $rows = null === $object
            ? $this->connection->fetchAllAssociative('SELECT * FROM '.self::TABLE.' ORDER BY email')
            : $this->connection->fetchAllAssociative('SELECT * FROM '.self::TABLE.' WHERE object = ? ORDER BY email', [$object]);

        return array_map(self::hydrate(...), $rows);
    }

    public function countOf(string $object): int
    {
        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM '.self::TABLE.' WHERE object = ?', [$object]);

        return is_numeric($count) ? (int) $count : 0;
    }

    public function count(): int
    {
        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM '.self::TABLE);

        return is_numeric($count) ? (int) $count : 0;
    }

    public function save(PortalIdentity $identity): void
    {
        $this->connection->executeStatement(
            'INSERT INTO '.self::TABLE.' (id, email, password_hash, active, email_verified_at, object, record_id, created_at, last_login_at, password_change_required)
                VALUES (:id, :email, :hash, :active, :verified, :object, :record, :created, :login, :change)
                ON CONFLICT (id) DO UPDATE SET email = EXCLUDED.email, password_hash = EXCLUDED.password_hash,
                    active = EXCLUDED.active, email_verified_at = EXCLUDED.email_verified_at, last_login_at = EXCLUDED.last_login_at,
                    password_change_required = EXCLUDED.password_change_required',
            [
                'id' => $identity->id->toRfc4122(),
                'email' => $identity->email(),
                'hash' => $identity->passwordHash(),
                'active' => $identity->isActive(),
                'verified' => $identity->emailVerifiedAt(),
                'object' => $identity->object,
                'record' => $identity->recordId,
                'created' => $identity->createdAt,
                'login' => $identity->lastLoginAt(),
                'change' => $identity->isPasswordChangeRequired(),
            ],
            [
                'active' => Types::BOOLEAN,
                'change' => Types::BOOLEAN,
                'verified' => Types::DATETIME_IMMUTABLE,
                'created' => Types::DATETIME_IMMUTABLE,
                'login' => Types::DATETIME_IMMUTABLE,
            ],
        );
    }

    public function delete(PortalIdentity $identity): void
    {
        // Its links go with it: their foreign key cascades.
        $this->connection->executeStatement('DELETE FROM '.self::TABLE.' WHERE id = ?', [$identity->id->toRfc4122()]);
    }

    /**
     * @param list<string> $parameters
     */
    private function one(string $condition, array $parameters): ?PortalIdentity
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM '.self::TABLE.' WHERE '.$condition, $parameters);

        return false === $row ? null : self::hydrate($row);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function hydrate(array $row): PortalIdentity
    {
        \assert(\is_string($row['id']) && \is_string($row['email']) && \is_string($row['object']) && \is_string($row['record_id']) && \is_string($row['created_at']));

        return new PortalIdentity(
            Uuid::fromString($row['id']),
            $row['email'],
            \is_string($row['password_hash']) ? $row['password_hash'] : null,
            (bool) $row['active'],
            self::date($row['email_verified_at']),
            $row['object'],
            $row['record_id'],
            new \DateTimeImmutable($row['created_at']),
            self::date($row['last_login_at']),
            (bool) $row['password_change_required'],
        );
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        return \is_string($value) ? new \DateTimeImmutable($value) : null;
    }
}
