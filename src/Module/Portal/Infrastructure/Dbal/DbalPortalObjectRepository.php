<?php

declare(strict_types=1);

namespace App\Module\Portal\Infrastructure\Dbal;

use App\Module\Portal\Domain\Model\PortalObject;
use App\Module\Portal\Domain\Repository\PortalObjectRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * portal_object, unqualified: the session's search_path finds it in the current workspace's data
 * schema, as fedale/rbac-bundle's tables are found.
 */
final class DbalPortalObjectRepository implements PortalObjectRepository
{
    private const string TABLE = 'portal_object';

    public function __construct(private readonly Connection $connection)
    {
    }

    public function find(string $object): ?PortalObject
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM '.self::TABLE.' WHERE object = ?', [$object]);

        return false === $row ? null : self::hydrate($row);
    }

    public function all(): array
    {
        $objects = [];
        foreach ($this->connection->fetchAllAssociative('SELECT * FROM '.self::TABLE.' ORDER BY object') as $row) {
            $object = self::hydrate($row);
            $objects[$object->object] = $object;
        }

        return $objects;
    }

    public function save(PortalObject $object): void
    {
        $this->connection->executeStatement(
            'INSERT INTO '.self::TABLE.' (object, email_field, created_at) VALUES (:object, :field, :created) ON CONFLICT (object) DO UPDATE SET email_field = EXCLUDED.email_field',
            ['object' => $object->object, 'field' => $object->emailField, 'created' => $object->createdAt],
            ['created' => Types::DATETIME_IMMUTABLE],
        );
    }

    public function delete(string $object): void
    {
        $this->connection->executeStatement('DELETE FROM '.self::TABLE.' WHERE object = ?', [$object]);
    }

    public function rename(string $object, string $newName): void
    {
        // portal_identity.object follows: its foreign key cascades on update.
        $this->connection->executeStatement('UPDATE '.self::TABLE.' SET object = ? WHERE object = ?', [$newName, $object]);
    }

    public function renameEmailField(string $object, string $field, ?string $newName): void
    {
        $this->connection->executeStatement('UPDATE '.self::TABLE.' SET email_field = ? WHERE object = ? AND email_field = ?', [$newName, $object, $field]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function hydrate(array $row): PortalObject
    {
        \assert(\is_string($row['object']) && \is_string($row['created_at']));

        return new PortalObject(
            $row['object'],
            \is_string($row['email_field']) ? $row['email_field'] : null,
            new \DateTimeImmutable($row['created_at']),
        );
    }
}
