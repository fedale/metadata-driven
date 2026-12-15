<?php

declare(strict_types=1);

namespace App\Module\Record\Infrastructure\Dbal;

use App\Module\FieldType\Contract\Dto\WidgetKind;
use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Application\FieldAccess;
use App\Module\Record\Application\RecordLabels;
use App\Module\Search\Contract\Dto\SearchMatch;
use App\Module\Search\Contract\SearchConfigurationInterface;

/**
 * The object's search of a term, as SQL on its table aliased "t": the grid's search box and the
 * API's ?q= (RecordFinderInterface::search()) match the same records.
 *
 * The object's search handler turns the term into clauses, AND-ed, each one matching any of its
 * fields; LOWER(column) is the expression the trigram indexes are built on. A field the reader
 * may not read is left out of theirs, not refused. A relation or a many-to-many field matches
 * through the label of a live record it points at; a target without a label field, or one the
 * reader may not read, matches nothing (a match would tell its labels), nor does a record out of
 * their read scope (RecordTable::andReadable()).
 */
final readonly class RecordSearchTerm
{
    /** Alias of the object table. */
    public const string ALIAS = 't';
    /** Aliases of a link table and of its linked object's table, inside a subquery. */
    public const string LINK_ALIAS = 'l';
    public const string LINKED_ALIAS = 'x';
    /** Of a label of a tags field, inside a subquery. */
    public const string LABEL_ALIAS = 'lbl';

    public function __construct(
        private MetadataRegistryInterface $metadata,
        private RecordTable $table,
        private SearchConfigurationInterface $search,
        private RecordLabels $labels,
        private FieldTypeRegistryInterface $fieldTypes,
        private FieldAccess $fieldAccess,
    ) {
    }

    /**
     * The conditions of the term, one per clause, and their parameters (named <prefix><n>).
     *
     * @param list<string>|null $fields the fields searched; null for the object's
     *
     * @return array{list<string>, array<string, string>}
     */
    public function conditions(ObjectDefinitionDto $object, string $term, ?array $fields, string $prefix = 'q'): array
    {
        $conditions = [];
        $params = [];
        foreach ($this->search->clauses($object, $term, $fields) as $index => $clause) {
            $param = $prefix.$index;
            $matches = [];
            foreach ($clause->fields as $attribute) {
                if (!$object->hasField($attribute)) {
                    continue;
                }
                $field = $object->field($attribute);
                if ($this->table->isWriteOnly($field) || !$this->fieldAccess->canRead($object, $field)) {
                    continue;
                }
                $match = $this->match($object, $field, $param);
                if (null !== $match) {
                    $matches[] = $match;
                }
            }
            $pattern = RecordTable::escapeLike($clause->value).'%';
            $conditions[] = '('.([] === $matches ? 'FALSE' : implode(' OR ', $matches)).')';
            $params[$param] = SearchMatch::Contains === $clause->match ? '%'.$pattern : $pattern;
        }

        return [$conditions, $params];
    }

    /**
     * "A label of the field matches": the correlated EXISTS over the labels of the row, the
     * condition given on LOWER() of a label.
     */
    public function anyLabel(FieldDefinitionDto $field, string $condition): string
    {
        $label = $this->table->quote(self::LABEL_ALIAS);

        return \sprintf(
            'EXISTS (SELECT 1 FROM jsonb_array_elements_text(%s) %s WHERE %s)',
            $this->table->column($field->columnName, self::ALIAS),
            $label,
            \sprintf($condition, 'LOWER('.$label.')'),
        );
    }

    /**
     * FROM and WHERE of a subquery on the live records linked to the current row of the object
     * table by a many-to-many field; the link table is aliased "l", the linked records "x".
     */
    public function linkedFrom(ObjectDefinitionDto $object, FieldDefinitionDto $field): string
    {
        $links = $this->table->links($object, $field);

        return \sprintf(
            'FROM %1$s %2$s JOIN %3$s %4$s ON %5$s = %2$s.%6$s AND %7$s IS NULL WHERE %2$s.%8$s = %9$s%10$s',
            $links->table,
            $this->table->quote(self::LINK_ALIAS),
            $links->targetTable,
            $this->table->quote(self::LINKED_ALIAS),
            $this->table->column('id', self::LINKED_ALIAS),
            $links->targetColumn,
            $this->table->column('deleted_at', self::LINKED_ALIAS),
            $links->recordColumn,
            $this->table->column('id', self::ALIAS),
            $links->andLive($this->table->quote(self::LINK_ALIAS)),
        );
    }

    /**
     * The condition "the field matches the bound pattern"; null for a field with no text of its
     * own (a file, a password).
     */
    private function match(ObjectDefinitionDto $object, FieldDefinitionDto $field, string $param): ?string
    {
        $type = $this->fieldTypes->get($field->type);
        if (WidgetKind::Tags === $type->widget($field->settings)->kind) {
            return $this->anyLabel($field, '%s LIKE :'.$param);
        }
        $target = $field->target();
        if (null === $target) {
            return $type->isSortable() ? \sprintf('LOWER(%s) LIKE :%s', $this->table->asText($field, self::ALIAS), $param) : null;
        }
        $targetObject = $this->metadata->getObject($target);
        $labelField = $this->table->mayRead($targetObject->name) ? $this->labels->fieldFor($targetObject) : null;
        if (null === $labelField) {
            return 'FALSE';
        }
        $label = \sprintf('LOWER(%s) LIKE :%s', $this->table->asText($labelField, self::LINKED_ALIAS), $param).$this->table->andReadable($targetObject, self::LINKED_ALIAS);
        if (null !== $field->manyToMany()) {
            return \sprintf('EXISTS (SELECT 1 %s AND %s)', $this->linkedFrom($object, $field), $label);
        }

        return \sprintf(
            'EXISTS (SELECT 1 FROM %s %s WHERE %s = %s AND %s IS NULL AND %s)',
            $this->table->table($targetObject),
            $this->table->quote(self::LINKED_ALIAS),
            $this->table->column('id', self::LINKED_ALIAS),
            $this->table->column($field->columnName, self::ALIAS),
            $this->table->column('deleted_at', self::LINKED_ALIAS),
            $label,
        );
    }
}
