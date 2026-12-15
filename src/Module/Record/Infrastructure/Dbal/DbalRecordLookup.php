<?php

declare(strict_types=1);

namespace App\Module\Record\Infrastructure\Dbal;

use App\Module\Metadata\Contract\Dto\KeyType;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Application\FieldAccess;
use App\Module\Record\Application\RecordLabels;
use App\Module\Record\Contract\Dto\RecordLabel;
use App\Module\Record\Contract\RecordLookupInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;

final class DbalRecordLookup implements RecordLookupInterface
{
    public function __construct(
        private readonly Connection $connection,
        private readonly MetadataRegistryInterface $metadata,
        private readonly RecordTable $table,
        private readonly RecordLabels $labels,
        private readonly FieldAccess $fieldAccess,
    ) {
    }

    public function search(string $objectName, string $term, int $limit = 20, array $filters = []): array
    {
        $object = $this->metadata->getObject($objectName);
        [$qb, $label] = $this->query($object);

        $index = 0;
        foreach ($filters as $fieldName => $id) {
            // Whitelisted: only a relation field of the object, compared as a key of its target.
            if (!$object->hasField($fieldName) || null === $object->field($fieldName)->relation()) {
                throw new \InvalidArgumentException(\sprintf('Object "%s" has no relation field "%s" to filter on.', $object->name, $fieldName));
            }
            // Which records point at the chosen one is the relation's value.
            if (!$this->fieldAccess->canRead($object, $object->field($fieldName))) {
                throw new \InvalidArgumentException(\sprintf('Field "%s" of "%s" cannot be read.', $fieldName, $object->name));
            }
            $keyType = $this->table->targetKeyType($object->field($fieldName)) ?? KeyType::Uuid;
            $id = $keyType->normalize($id);
            if (null === $id) {
                // No record of the target has it: none points at it.
                return [];
            }
            $param = 'filter'.$index++;
            $qb->andWhere(\sprintf('%s = :%s', $this->table->column($object->field($fieldName)->columnName), $param))
                ->setParameter($param, $id, $keyType->dbalType());
        }

        $term = trim($term);
        if ('' !== $term && null !== $label) {
            $qb->andWhere(\sprintf('LOWER(%s) LIKE :term', $label))
                ->setParameter('term', '%'.RecordTable::escapeLike(mb_strtolower($term)).'%');
        }
        if (null !== $label) {
            $qb->orderBy($label, 'ASC');
        }
        $qb->addOrderBy($this->table->column('id'), 'ASC')->setMaxResults(max(1, $limit));

        return array_map($this->toLabel(...), $qb->executeQuery()->fetchAllAssociative());
    }

    public function labels(string $objectName, array $ids): array
    {
        $object = $this->metadata->getObject($objectName);
        $ids = array_values(array_filter(array_map($object->keyType->normalize(...), $ids), is_string(...)));
        if ([] === $ids) {
            return [];
        }

        [$qb] = $this->query($object);
        $qb->andWhere(\sprintf('%s IN (:ids)', $this->table->column('id')))
            ->setParameter('ids', $ids, ArrayParameterType::STRING);

        $labels = [];
        foreach ($qb->executeQuery()->fetchAllAssociative() as $row) {
            $record = $this->toLabel($row);
            $labels[$record->id] = $record->label;
        }

        return $labels;
    }

    /**
     * The records out of the reader's read scope are left out, as deleted ones: a picker doesn't
     * offer them, and their labels are their data (the callers name them by their id).
     *
     * @return array{QueryBuilder, string|null} the query on live records, and the label expression
     */
    private function query(ObjectDefinitionDto $object): array
    {
        $labelField = $this->labels->fieldFor($object);
        $label = null !== $labelField ? $this->table->asText($labelField) : null;

        $qb = $this->connection->createQueryBuilder()
            ->select($this->table->column('id').', '.($label ?? 'NULL').' AS label')
            ->from($this->table->table($object))
            ->where($this->table->column('deleted_at').' IS NULL'.$this->table->andReadable($object));

        return [$qb, $label];
    }

    /**
     * @param array<string, mixed> $row
     */
    private function toLabel(array $row): RecordLabel
    {
        $id = KeyType::fromDatabase($row['id'] ?? null) ?? '';
        $label = \is_string($row['label'] ?? null) && '' !== trim($row['label']) ? $row['label'] : RecordLabels::fallback($id);

        return new RecordLabel($id, $label);
    }
}
