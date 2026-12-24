<?php

declare(strict_types=1);

namespace App\Module\Record\Infrastructure\Dbal;

use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\FieldRuleRecordsInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * Reads with no read scope: the rule holds for every record, whoever asks may read or not.
 */
final class DbalFieldRuleRecords implements FieldRuleRecordsInterface
{
    public function __construct(
        private readonly Connection $connection,
        private readonly MetadataRegistryInterface $metadata,
        private readonly RecordTable $table,
    ) {
    }

    public function someLackAValue(string $objectName, string $fieldName): bool
    {
        $object = $this->metadata->getObject($objectName);
        $field = $object->field($fieldName);
        $sql = \sprintf('SELECT 1 FROM %s r WHERE %s IS NULL AND %s', $this->table->table($object), $this->table->column('deleted_at', 'r'), $this->empty($object, $field));
        $parameters = $types = [];
        if (null !== $condition = $field->condition) {
            // A field that does not apply is not required (FieldConditionDto::isMetBy()): a
            // boolean as text is "true" or "false", as the condition names it.
            $sql .= \sprintf(' AND CAST(%s AS TEXT) IN (?)', $this->table->column($object->field($condition->field)->columnName, 'r'));
            $parameters = [$condition->values];
            $types = [ArrayParameterType::STRING];
        }

        return false !== $this->connection->fetchOne($sql.' LIMIT 1', $parameters, $types);
    }

    public function someShareAValue(string $objectName, string $fieldName): bool
    {
        $object = $this->metadata->getObject($objectName);
        $column = $this->table->column($object->field($fieldName)->columnName);

        return false !== $this->connection->fetchOne(\sprintf(
            'SELECT 1 FROM %s WHERE %2$s IS NOT NULL GROUP BY %2$s HAVING COUNT(*) > 1 LIMIT 1',
            $this->table->table($object),
            $column,
        ));
    }

    /**
     * The record "r" has no value in the field, as the record pipeline sees it: no column value (a
     * blank text is none), no linked record that is not deleted, no file listed.
     */
    private function empty(ObjectDefinitionDto $object, FieldDefinitionDto $field): string
    {
        $id = $this->table->column('id', 'r');
        if (null !== $field->fileList()) {
            return \sprintf('NOT EXISTS (SELECT 1 FROM %s l WHERE l.%s = %s)', $this->table->fileListTable($object, $field), $this->table->quote('record_id'), $id);
        }
        if (null !== $field->manyToMany()) {
            $links = $this->table->links($object, $field);

            return \sprintf(
                'NOT EXISTS (SELECT 1 FROM %s l JOIN %s t ON t.%s = l.%s AND t.%s IS NULL WHERE l.%s = %s%s)',
                $links->table,
                $links->targetTable,
                $this->table->quote('id'),
                $links->targetColumn,
                $this->table->quote('deleted_at'),
                $links->recordColumn,
                $id,
                $links->andLive('l'),
            );
        }
        $column = $this->table->column($field->columnName, 'r');

        return \in_array($this->table->typeOf($field), [Types::STRING, Types::TEXT], true)
            ? \sprintf('(%1$s IS NULL OR %1$s !~ \'\S\')', $column)
            : $column.' IS NULL';
    }
}
