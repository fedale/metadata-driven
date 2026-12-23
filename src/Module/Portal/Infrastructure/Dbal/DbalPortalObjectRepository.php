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
    private const string LOGIN_FIELDS = 'portal_login_field';

    public function __construct(private readonly Connection $connection)
    {
    }

    public function find(string $object): ?PortalObject
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM '.self::TABLE.' WHERE object = ?', [$object]);

        return false === $row ? null : self::hydrate($row, $this->loginFields($object)[$object] ?? []);
    }

    public function all(): array
    {
        $objects = [];
        $loginFields = $this->loginFields(null);
        foreach ($this->connection->fetchAllAssociative('SELECT * FROM '.self::TABLE.' ORDER BY object') as $row) {
            $object = self::hydrate($row, \is_string($row['object']) ? $loginFields[$row['object']] ?? [] : []);
            $objects[$object->object] = $object;
        }

        return $objects;
    }

    public function save(PortalObject $object): void
    {
        $this->connection->executeStatement(
            'INSERT INTO '.self::TABLE.' (object, email_field, default_role, signup_form, signup_role, signup_domains, created_at) VALUES (:object, :field, :role, :form, :signupRole, :domains, :created)'
            .' ON CONFLICT (object) DO UPDATE SET email_field = EXCLUDED.email_field, default_role = EXCLUDED.default_role, signup_form = EXCLUDED.signup_form, signup_role = EXCLUDED.signup_role, signup_domains = EXCLUDED.signup_domains',
            ['object' => $object->object, 'field' => $object->emailField, 'role' => $object->defaultRole, 'form' => $object->signupForm, 'signupRole' => $object->signupRole, 'domains' => $object->signupDomains, 'created' => $object->createdAt],
            ['created' => Types::DATETIME_IMMUTABLE, 'domains' => Types::JSON],
        );
        $this->connection->executeStatement('DELETE FROM '.self::LOGIN_FIELDS.' WHERE object = ?', [$object->object]);
        foreach ($object->loginFields as $position => $field) {
            $this->connection->insert(self::LOGIN_FIELDS, ['object' => $object->object, 'field' => $field, 'position' => $position]);
        }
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

    public function renameField(string $object, string $field, ?string $newName): void
    {
        $this->connection->executeStatement('UPDATE '.self::TABLE.' SET email_field = ? WHERE object = ? AND email_field = ?', [$newName, $object, $field]);
        null === $newName
            ? $this->connection->executeStatement('DELETE FROM '.self::LOGIN_FIELDS.' WHERE object = ? AND field = ?', [$object, $field])
            : $this->connection->executeStatement('UPDATE '.self::LOGIN_FIELDS.' SET field = ? WHERE object = ? AND field = ?', [$newName, $object, $field]);
    }

    public function renameRole(string $role, ?string $newName): void
    {
        $this->connection->executeStatement('UPDATE '.self::TABLE.' SET default_role = ? WHERE default_role = ?', [$newName, $role]);
        $this->connection->executeStatement('UPDATE '.self::TABLE.' SET signup_role = ? WHERE signup_role = ?', [$newName, $role]);
    }

    /**
     * The login fields of one portal object, or of all ($object null), in order.
     *
     * @return array<string, list<string>> by object name
     */
    private function loginFields(?string $object): array
    {
        $rows = null === $object
            ? $this->connection->fetchAllAssociative('SELECT object, field FROM '.self::LOGIN_FIELDS.' ORDER BY object, position')
            : $this->connection->fetchAllAssociative('SELECT object, field FROM '.self::LOGIN_FIELDS.' WHERE object = ? ORDER BY position', [$object]);
        $fields = [];
        foreach ($rows as $row) {
            if (\is_string($row['object']) && \is_string($row['field'])) {
                $fields[$row['object']][] = $row['field'];
            }
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $loginFields
     */
    private static function hydrate(array $row, array $loginFields): PortalObject
    {
        \assert(\is_string($row['object']) && \is_string($row['created_at']));

        return new PortalObject(
            $row['object'],
            \is_string($row['email_field']) ? $row['email_field'] : null,
            new \DateTimeImmutable($row['created_at']),
            $loginFields,
            \is_string($row['default_role']) ? $row['default_role'] : null,
            \is_string($row['signup_form']) ? $row['signup_form'] : null,
            \is_string($row['signup_role']) ? $row['signup_role'] : null,
            self::domains($row['signup_domains']),
        );
    }

    /**
     * @return list<string>
     */
    private static function domains(mixed $json): array
    {
        $domains = \is_string($json) ? json_decode($json, true) : null;

        return \is_array($domains) ? array_values(array_filter($domains, \is_string(...))) : [];
    }
}
