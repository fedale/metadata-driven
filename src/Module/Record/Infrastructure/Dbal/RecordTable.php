<?php

declare(strict_types=1);

namespace App\Module\Record\Infrastructure\Dbal;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\KeyType;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Shared\Database\DataSchema;
use App\Shared\Workspace\CurrentWorkspace;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * SQL vocabulary of an object table: quoted identifiers, DBAL binding types, hydration.
 *
 * Identifiers always come from the metadata registry, never from user input, and are quoted.
 */
final class RecordTable
{
    public function __construct(
        private readonly Connection $connection,
        private readonly FieldTypeRegistryInterface $fieldTypes,
        private readonly MetadataRegistryInterface $metadata,
        private readonly CurrentWorkspace $workspace,
        private readonly AccessCheckerInterface $access,
        private readonly Security $security,
        private readonly RecordScopeSql $scopes,
    ) {
    }

    /**
     * Where the links of a many-to-many field of $object live: its link table, or the table of
     * the junction object it goes through.
     */
    public function links(ObjectDefinitionDto $object, FieldDefinitionDto $field): LinkSource
    {
        $settings = $field->manyToMany() ?? throw new \LogicException(\sprintf('Field "%s.%s" is not many-to-many: it has no links.', $object->name, $field->name));
        $target = $this->metadata->getObject($settings->target);
        if ($settings->goesThrough()) {
            $junction = $this->metadata->getObject((string) $settings->through);

            return new LinkSource(
                $this->table($junction),
                $this->quote($junction->field((string) $settings->throughSource)->columnName),
                $this->quote($junction->field((string) $settings->throughTarget)->columnName),
                $this->table($target),
                $this->quote('deleted_at'),
                isJunction: true,
                recordType: $object->keyType->dbalType(),
                targetType: $target->keyType->dbalType(),
            );
        }

        return new LinkSource(
            $this->quote($this->workspace->dataSchema()).'.'.$this->quote(DataSchema::linkTable($object->name, $field->columnName)),
            $this->quote('record_id'),
            $this->quote('target_id'),
            $this->table($target),
            recordType: $object->keyType->dbalType(),
            targetType: $target->keyType->dbalType(),
        );
    }

    /**
     * The link table of a file field holding several files (record_id, target_id, position),
     * quoted and qualified. Not a LinkSource: its targets are files of core.file, which belongs
     * to the File module, not records to join.
     */
    public function fileListTable(ObjectDefinitionDto $object, FieldDefinitionDto $field): string
    {
        if (null === $field->fileList()) {
            throw new \LogicException(\sprintf('Field "%s.%s" does not hold several files: it has no file list.', $object->name, $field->name));
        }

        return $this->quote($this->workspace->dataSchema()).'.'.$this->quote(DataSchema::linkTable($object->name, $field->columnName));
    }

    public function table(ObjectDefinitionDto $object): string
    {
        return $this->quote($this->workspace->dataSchema()).'.'.$this->quote($object->tableName);
    }

    public function quote(string $identifier): string
    {
        return $this->connection->quoteSingleIdentifier($identifier);
    }

    /**
     * DBAL type used to bind and read the column of a field. A relation holds a key of its
     * target, and a many-to-many field links to them: the type of that key.
     */
    public function typeOf(FieldDefinitionDto $field): string
    {
        $target = $this->targetKeyType($field);

        return null !== $target ? $target->dbalType() : $this->fieldTypes->get($field->type)->columnSpec($field->settings)->type->value;
    }

    /**
     * The type of the keys a relation or many-to-many field holds; null for any other field.
     */
    public function targetKeyType(FieldDefinitionDto $field): ?KeyType
    {
        $target = $field->relation()->target ?? $field->manyToMany()?->target;
        if (null === $target) {
            return null;
        }

        // An archived field may point at an archived object: its table is still there.
        $definition = $this->metadata->hasObject($target) ? $this->metadata->getObject($target) : ($this->metadata->archivedObjects()[$target] ?? null);

        return null === $definition ? KeyType::Uuid : $definition->keyType;
    }

    /**
     * DBAL type binding an id of a record of the object: the type of its key.
     */
    public function idType(ObjectDefinitionDto $object): string
    {
        return $object->keyType->dbalType();
    }

    /**
     * A write-only field (a password) is stored but never selected.
     */
    public function isWriteOnly(FieldDefinitionDto $field): bool
    {
        return $this->fieldTypes->get($field->type)->isWriteOnly();
    }

    /**
     * A quoted column, qualified by a table alias when given.
     */
    public function column(string $columnName, ?string $alias = null): string
    {
        return (null !== $alias ? $this->quote($alias).'.' : '').$this->quote($columnName);
    }

    /**
     * @param array<string, true> $hidden fields left out too, by name: those the user may not
     *                                    read (FieldAccess), which a grid doesn't fetch
     *
     * @return string comma separated, quoted list of the columns read by hydrate(), write-only ones left out
     */
    public function selectList(ObjectDefinitionDto $object, ?string $alias = null, array $hidden = []): string
    {
        $columns = ['id', 'created_at', 'updated_at'];
        $rollups = [];
        foreach ($object->fields as $name => $field) {
            if (isset($hidden[$name])) {
                continue;
            }
            if ($field->storesColumn() && !$this->isWriteOnly($field)) {
                $columns[] = $field->columnName;
            } elseif (null !== $field->rollup()) {
                // No column: its subquery, under its name (hydrate() reads it there).
                $rollups[] = $this->rollup($object, $field, $alias).' AS '.$this->quote($field->columnName);
            }
        }

        return implode(', ', [...array_map(fn (string $column): string => $this->column($column, $alias), $columns), ...$rollups]);
    }

    /**
     * What a field's value is in SQL, for a filter or a sort: its column, or a rollup's subquery.
     */
    public function valueExpression(ObjectDefinitionDto $object, FieldDefinitionDto $field, ?string $alias = null): string
    {
        return null !== $field->rollup() ? $this->rollup($object, $field, $alias) : $this->column($field->columnName, $alias);
    }

    /**
     * Whether the records of an object may be read by whoever reads now: the user, or whoever a
     * workflow or an import acts as. With no one signed in (a command, the system), no permission
     * is checked, here as anywhere records are read. What a record shows of records it points at
     * (a rollup, a related record's label) goes through it.
     */
    public function mayRead(string $objectName): bool
    {
        return null === $this->security->getUser() || $this->access->canRecords($objectName, RecordAction::Read);
    }

    /**
     * Which rows of an object whoever reads now may read (their read scope, RecordScopeSql), as
     * " AND <condition>" on its table under $alias (its own name when null); nothing for every
     * row. mayRead() is the object's gate, this its rows: a related record out of scope gives a
     * rollup nothing and is named by its id, as a record of an object they may not read.
     */
    public function andReadable(ObjectDefinitionDto $object, ?string $alias = null): string
    {
        $condition = $this->scopes->readable($object, $alias);

        return null === $condition ? '' : ' AND '.$condition;
    }

    /**
     * A rollup's value (docs/field-types.md, "rollup"): a subquery on the related records, not
     * deleted, holding its conditions, correlated with the record read ($alias, or the table's own
     * name). Its identifiers come from the metadata; its conditions' values were checked against
     * their fields when the rollup was saved, and are written as quoted literals.
     *
     * The related records are read for whoever may read them only: for anyone else (the user, or
     * whoever a workflow or an import acts as) the rollup has no value, in the record, the grid's
     * filters and its sorts alike, so that nothing of records they may not read shows through a
     * count or a sum (as the related records listed on a record's page). With no one signed in
     * (a command, the system), no permission is checked, here as anywhere records are read. Of
     * the records they may read, those in their read scope only (andReadable()).
     */
    private function rollup(ObjectDefinitionDto $object, FieldDefinitionDto $field, ?string $alias): string
    {
        $rollup = $field->rollup() ?? throw new \LogicException(\sprintf('Field "%s.%s" is no rollup.', $object->name, $field->name));
        $relatedName = $rollup->throughRelation() ? (string) $rollup->sourceObject() : (string) $object->field($rollup->source)->manyToMany()?->target;
        if (!$this->mayRead($relatedName)) {
            return \sprintf('CAST(NULL AS %s)', match (true) {
                'count' === $rollup->function => 'bigint',
                'date' === $rollup->returns => 'date',
                default => 'numeric',
            });
        }
        $outer = $this->column('id', $alias ?? $object->tableName);
        $records = $this->quote('rollup_'.$field->columnName);
        if ($rollup->throughRelation()) {
            $related = $this->metadata->getObject((string) $rollup->sourceObject());
            $from = $this->table($related).' '.$records;
            $where = [\sprintf('%s.%s = %s', $records, $this->quote($related->field($rollup->sourceField())->columnName), $outer)];
        } else {
            $source = $object->field($rollup->source);
            $related = $this->metadata->getObject((string) $source->manyToMany()?->target);
            $links = $this->links($object, $source);
            $link = $this->quote('rollup_link_'.$field->columnName);
            $from = \sprintf('%s %s JOIN %s %s ON %s.%s = %s.%s%s', $links->table, $link, $links->targetTable, $records, $records, $this->quote('id'), $link, $links->targetColumn, $links->andLive($link));
            $where = [\sprintf('%s.%s = %s', $link, $links->recordColumn, $outer)];
        }
        $where[] = $records.'.'.$this->quote('deleted_at').' IS NULL'.$this->andReadable($related, 'rollup_'.$field->columnName);
        foreach ($rollup->conditions() as $condition) {
            if (null === $condition) {
                continue;
            }
            $column = $records.'.'.$this->quote($related->field($condition['field'])->columnName);
            $where[] = match ($condition['op']) {
                'is empty' => $column.' IS NULL',
                'is not empty' => $column.' IS NOT NULL',
                'contains' => \sprintf('CAST(%s AS TEXT) ILIKE %s', $column, $this->connection->quote('%'.self::escapeLike((string) $condition['value']).'%')),
                default => \sprintf('%s %s %s', $column, $condition['op'], $this->connection->quote((string) $condition['value'])),
            };
        }
        $value = null === $rollup->field ? null : $records.'.'.$this->quote($related->field($rollup->field)->columnName);
        $aggregate = match ($rollup->function) {
            'sum' => \sprintf('CAST(COALESCE(SUM(%s), 0) AS numeric(18,%d))', $value, $rollup->decimals),
            'avg' => \sprintf('CAST(AVG(%s) AS numeric(18,%d))', $value, $rollup->decimals),
            'min', 'max' => 'date' === $rollup->returns
                ? \sprintf('%s(%s)', strtoupper($rollup->function), $value)
                : \sprintf('CAST(%s(%s) AS numeric(18,%d))', strtoupper($rollup->function), $value, $rollup->decimals),
            default => 'COUNT(*)',
        };

        return \sprintf('(SELECT %s FROM %s WHERE %s)', $aggregate, $from, implode(' AND ', $where));
    }

    /**
     * The column as text, for LIKE and case-insensitive comparisons on any field type.
     * LOWER() of it, on a text column, is the expression the trigram indexes are built on.
     */
    public function asText(FieldDefinitionDto $field, ?string $alias = null): string
    {
        $column = $this->column($field->columnName, $alias);

        return \in_array($this->typeOf($field), [Types::STRING, Types::TEXT], true) ? $column : 'CAST('.$column.' AS TEXT)';
    }

    /**
     * Escapes the LIKE wildcards of a user term (PostgreSQL's default escape character is "\\").
     */
    public static function escapeLike(string $term): string
    {
        return addcslashes($term, '\\%_');
    }

    /**
     * @param array<string, mixed>        $row   as returned by a query on selectList()
     * @param array<string, list<string>> $links the linked ids of the many-to-many fields and the
     *                                           file ids of the file lists, by field name: they
     *                                           are not part of the row; a field left out holds
     *                                           an empty list
     */
    public function hydrate(ObjectDefinitionDto $object, array $row, array $links = []): RecordOutput
    {
        $values = [];
        foreach ($object->fields as $name => $field) {
            if (null !== $field->rollup()) {
                $values[$name] = $this->toPhp($row[$field->columnName] ?? null, $this->typeOf($field));
                continue;
            }
            if (!$field->storesColumn()) {
                $values[$name] = $links[$name] ?? [];
                continue;
            }
            if ($this->isWriteOnly($field)) {
                continue;
            }
            // A key is always a string: the driver returns an integer one as an int.
            $values[$name] = null !== $this->targetKeyType($field)
                ? KeyType::fromDatabase($row[$field->columnName] ?? null)
                : $this->toPhp($row[$field->columnName] ?? null, $this->typeOf($field));
        }

        $id = KeyType::fromDatabase($row['id'] ?? null);
        $createdAt = $this->toPhp($row['created_at'] ?? null, Types::DATETIME_IMMUTABLE);
        $updatedAt = $this->toPhp($row['updated_at'] ?? null, Types::DATETIME_IMMUTABLE);
        if (!\is_string($id) || !$createdAt instanceof \DateTimeImmutable || !$updatedAt instanceof \DateTimeImmutable) {
            throw new \UnexpectedValueException(\sprintf('Corrupted system columns in table "%s".', $object->tableName));
        }

        return new RecordOutput($id, $object->name, $values, $createdAt, $updatedAt);
    }

    private function toPhp(mixed $value, string $type): mixed
    {
        return Type::getType($type)->convertToPHPValue($value, $this->connection->getDatabasePlatform());
    }
}
