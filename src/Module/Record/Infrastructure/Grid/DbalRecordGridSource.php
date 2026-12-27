<?php

declare(strict_types=1);

namespace App\Module\Record\Infrastructure\Grid;

use App\Module\FieldType\Contract\Dto\WidgetKind;
use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\File\Contract\FileStorageInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\KeyType;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Preference\Contract\FormatsInterface;
use App\Module\Record\Application\FieldAccess;
use App\Module\Record\Application\Grid\RecordGridSourceInterface;
use App\Module\Record\Application\RecordLabels;
use App\Module\Record\Application\RecordValueText;
use App\Module\Record\Contract\RecordColumnsInterface;
use App\Module\Record\Infrastructure\Dbal\RecordSearchTerm;
use App\Module\Record\Infrastructure\Dbal\RecordTable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use Fedale\GridviewBundle\Board\LaneSummary;
use Fedale\GridviewBundle\DataSource\FilterCriterion;
use Fedale\GridviewBundle\DataSource\FilterOperator;
use Fedale\GridviewBundle\DataSource\GridQuery;
use Fedale\GridviewBundle\DataSource\SortDirection;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Runs a grid query on an object table with DBAL.
 *
 * Every attribute is resolved against the object definition (whitelist) and quoted:
 * nothing from the request reaches the SQL as an identifier.
 */
final class DbalRecordGridSource implements RecordGridSourceInterface
{
    /** System columns a grid may sort on, besides the fields. */
    private const array SORTABLE_SYSTEM_COLUMNS = ['created_at', 'updated_at'];
    /** Alias of the object table; related tables are joined as r0, r1... */
    private const string ALIAS = RecordSearchTerm::ALIAS;
    /** Aliases of a link table and of its linked object's table, inside a subquery. */
    private const string LINK_ALIAS = RecordSearchTerm::LINK_ALIAS;
    private const string LINKED_ALIAS = RecordSearchTerm::LINKED_ALIAS;
    /** Of a label of a tags field, inside a subquery. */
    private const string LABEL_ALIAS = RecordSearchTerm::LABEL_ALIAS;
    /** Of the SQL column carrying the linked ids of a many-to-many field or the file ids of a file list ("<field>__ids"). */
    private const string LINK_IDS_SUFFIX = '__ids';
    /** Between the labels of the linked records in a cell. */
    private const string LINK_LABEL_SEPARATOR = ', ';

    /** The rows an unbounded fetch() reads at most, inside atMost(). */
    private ?int $atMost = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly MetadataRegistryInterface $metadata,
        // The labels in the reader's language: the totals of a board are texts.
        #[Target('localizedMetadata')]
        private readonly MetadataRegistryInterface $localized,
        private readonly RecordTable $table,
        private readonly RecordLabels $labels,
        private readonly FieldTypeRegistryInterface $fieldTypes,
        private readonly FileStorageInterface $files,
        private readonly FormatsInterface $formats,
        private readonly FieldAccess $fieldAccess,
        private readonly RecordSearchTerm $searchTerm,
        /** @var iterable<RecordColumnsInterface> */
        #[AutowireIterator('app.record_columns')]
        private readonly iterable $extraColumns = [],
    ) {
    }

    public function atMost(int $limit, callable $read): mixed
    {
        // For the time of the read only: the source is one service for every grid and request.
        [$previous, $this->atMost] = [$this->atMost, $limit];
        try {
            return $read();
        } finally {
            $this->atMost = $previous;
        }
    }

    public function count(GridQuery $query): int
    {
        $object = $this->object($query);

        $count = $this->filtered($object, $query)->select('COUNT(*)')->executeQuery()->fetchOne();

        return is_numeric($count) ? (int) $count : 0;
    }

    public function summarizeLanes(GridQuery $query, string $laneField, array $lanes): array
    {
        $object = $this->object($query);
        // The same rows as the cards'. The lane and the total are read as a filter would.
        $lane = $this->table->valueExpression($object, $this->columnField($object, $laneField), self::ALIAS);
        [$amount, $by] = $this->laneTotal($object, $query);
        $kind = null === $by ? 'NULL' : \sprintf("NULLIF(%s, '')", $this->table->asText($by, self::ALIAS));
        $sum = null === $amount ? 'NULL' : \sprintf('SUM(%s)', $this->table->valueExpression($object, $amount, self::ALIAS));
        $groups = $this->filtered($object, $query)
            ->select($lane.' AS lane', $kind.' AS kind', 'COUNT(*) AS records', $sum.' AS total')
            ->andWhere($lane.' IN (:lanes)')
            ->setParameter('lanes', $lanes, ArrayParameterType::STRING)
            ->groupBy('1, 2')
            ->orderBy('2', 'ASC NULLS LAST')
            ->executeQuery();

        $named = $this->localized->getObject($object->name);
        $counts = $totals = [];
        foreach ($groups->iterateAssociative() as $group) {
            $value = $this->string($group['lane']);
            $counts[$value] = ($counts[$value] ?? 0) + (is_numeric($group['records']) ? (int) $group['records'] : 0);
            // No amount among them: nothing to total, which is not zero.
            if (null !== $amount && is_numeric($group['total'])) {
                $totals[$value][] = $this->totalText($named->field($amount->name), (string) $group['total'], null === $by ? null : $named->field($by->name), \is_string($group['kind']) ? $group['kind'] : null);
            }
        }

        $summaries = [];
        foreach ($counts as $value => $count) {
            $summaries[$value] = new LaneSummary($count, $totals[$value] ?? []);
        }

        return $summaries;
    }

    /**
     * What GridQuery::$source asks to total in each lane: the number, and what tells its amounts
     * apart. Refused, as a filter would be, when the user may not read either: without the
     * currency, the amounts of several would be added up.
     *
     * @return array{FieldDefinitionDto|null, FieldDefinitionDto|null}
     */
    private function laneTotal(ObjectDefinitionDto $object, GridQuery $query): array
    {
        $total = \is_array($query->source) ? ($query->source[self::LANE_TOTAL] ?? null) : null;
        if (!\is_array($total) || !\is_string($total['field'] ?? null)) {
            return [null, null];
        }

        return [$this->columnField($object, $total['field']), \is_string($total['by'] ?? null) ? $this->columnField($object, $total['by']) : null];
    }

    /**
     * A total as the user reads it: "EUR 1,200.00"; with the name of the field when nothing else
     * says what it is.
     */
    private function totalText(FieldDefinitionDto $amount, string $total, ?FieldDefinitionDto $by, ?string $kind): string
    {
        $number = $this->formats->current()->number($total, RecordValueText::decimals($this->fieldTypes->get($amount->type)->widget($amount->settings)));
        if (null === $by) {
            return $amount->label.': '.$number;
        }
        if (null === $kind) {
            return \sprintf('%s (%s: –)', $number, $by->label);
        }

        // A select's label; a currency by its code, shorter than its name and the same everywhere.
        return ($this->fieldTypes->get($by->type)->widget($by->settings)->choices()[$kind] ?? $kind).' '.$number;
    }

    public function fetch(GridQuery $query): iterable
    {
        $object = $this->object($query);
        // What the user may not read is not even fetched (FieldAccess); filters, sorts and the
        // search refuse it (readableField()).
        $hidden = $this->fieldAccess->unreadable($object);
        $qb = $this->filtered($object, $query)
            ->select($this->table->selectList($object, self::ALIAS, $hidden))
            ->setFirstResult($query->offset)
            ->setMaxResults($query->limit ?? $this->atMost);

        // Each relation brings the label of the related record ("<field>__label"), when its
        // object may be read and the record is in the reader's scope: else none, and the grid
        // names the record by its id.
        $labels = [];
        foreach (array_diff_key($this->relationJoins($object), $hidden) as $fieldName => [$alias, $target, $labelField]) {
            $qb->leftJoin($this->table->quote(self::ALIAS), $this->table->table($target), $this->table->quote($alias), \sprintf(
                '%s = %s AND %s IS NULL%s',
                $this->table->column('id', $alias),
                $this->table->column($object->field($fieldName)->columnName, self::ALIAS),
                $this->table->column('deleted_at', $alias),
                $this->table->andReadable($target, $alias),
            ));
            if (null !== $labelField) {
                $labels[$fieldName] = $this->table->asText($labelField, $alias);
                $qb->addSelect($labels[$fieldName].' AS '.$this->table->quote($fieldName.self::LABEL_SUFFIX));
            }
        }

        // Each many-to-many field brings the labels of the linked records, joined, in the order
        // of the labels, and their ids in the same order.
        $linkFields = [];
        foreach (array_diff_key($object->fields, $hidden) as $fieldName => $field) {
            if (null !== $field->manyToMany()) {
                [$labelList, $idList] = $this->linkLists($object, $field);
                $qb->addSelect($labelList.' AS '.$this->table->quote($fieldName.self::LABEL_SUFFIX))
                    ->addSelect($idList.' AS '.$this->table->quote($fieldName.self::LINK_IDS_SUFFIX));
                $linkFields[] = $fieldName;
            }
        }
        // Each file list brings the ids of its files, in their order; withFiles() names them.
        $fileListFields = [];
        foreach (array_diff_key($object->fields, $hidden) as $fieldName => $field) {
            if (null !== $field->fileList()) {
                $qb->addSelect($this->fileIdList($object, $field).' AS '.$this->table->quote($fieldName.self::LINK_IDS_SUFFIX));
                $fileListFields[] = $fieldName;
            }
        }

        foreach ($query->sort as $order) {
            $qb->addOrderBy(
                $labels[$order->attribute] ?? $this->sortColumn($object, $order->attribute),
                SortDirection::Desc === $order->direction ? 'DESC' : 'ASC',
            );
        }
        if ([] === $query->sort) {
            $qb->addOrderBy($this->table->column('created_at', self::ALIAS), 'DESC');
        }
        // A unique tie-breaker keeps the pages stable whatever the user sorts on.
        $qb->addOrderBy($this->table->column('id', self::ALIAS), 'DESC');

        $page = [];
        foreach ($qb->executeQuery()->iterateAssociative() as $row) {
            $links = [];
            foreach ([...$linkFields, ...$fileListFields] as $fieldName) {
                $ids = $row[$fieldName.self::LINK_IDS_SUFFIX] ?? null;
                $links[$fieldName] = \is_string($ids) && '' !== $ids ? explode(',', $ids) : [];
            }
            $record = $this->table->hydrate($object, $row, $links);
            $values = ['id' => $record->id] + array_diff_key($record->values, $hidden);
            foreach ([...array_keys($labels), ...$linkFields] as $fieldName) {
                $label = $row[$fieldName.self::LABEL_SUFFIX] ?? null;
                $values[$fieldName.self::LABEL_SUFFIX] = \is_string($label) ? $label : null;
            }
            $page[] = $values;
        }

        yield from $this->withExtraColumns($object, $this->withFiles($object, $page, $hidden));
    }

    /**
     * Other modules' columns (RecordColumnsInterface), their values asked once for the page:
     * under each column's key, an empty text where a module gives none.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function withExtraColumns(ObjectDefinitionDto $object, array $rows): array
    {
        if ([] === $rows) {
            return $rows;
        }
        foreach ($this->extraColumns as $provider) {
            $columns = $provider->columnsFor($object->name);
            if ([] === $columns) {
                continue;
            }
            $values = $provider->valuesFor($object->name, array_map(self::rowId(...), $rows));
            foreach ($rows as $index => $row) {
                foreach ($columns as $column) {
                    $rows[$index][$column->key()] = $values[self::rowId($row)][$column->name] ?? '';
                }
            }
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rowId(array $row): string
    {
        $id = $row['id'] ?? null;

        return \is_string($id) || \is_int($id) ? (string) $id : '';
    }

    /**
     * The files of a page of rows, looked up in one query through the File module, which owns
     * core.file: under "<field>__file" (a list, in the order of the field) and their names,
     * joined by ", ", under "<field>__label". A file field holds an id, a file list a list of
     * ids.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, true>        $hidden the fields the user may not read
     *
     * @return list<array<string, mixed>>
     */
    private function withFiles(ObjectDefinitionDto $object, array $rows, array $hidden): array
    {
        $fileFields = array_keys(array_filter(array_diff_key($object->fields, $hidden), $this->isFile(...)));
        if ([] === $fileFields || [] === $rows) {
            return $rows;
        }
        $ids = [];
        foreach ($rows as $row) {
            foreach ($fileFields as $fieldName) {
                array_push($ids, ...self::fileIds($row[$fieldName] ?? null));
            }
        }
        $files = $this->files->findMany(array_values(array_unique($ids)));

        foreach ($rows as $index => $row) {
            foreach ($fileFields as $fieldName) {
                $held = [];
                foreach (self::fileIds($row[$fieldName] ?? null) as $id) {
                    $file = $files[strtolower($id)] ?? null;
                    if (null !== $file) {
                        $held[] = ['id' => $file->id, 'name' => $file->originalName, 'image' => $file->isImage()];
                    }
                }
                $rows[$index][$fieldName.self::FILE_SUFFIX] = $held;
                $rows[$index][$fieldName.self::LABEL_SUFFIX] = [] === $held ? null : implode(self::LINK_LABEL_SEPARATOR, array_column($held, 'name'));
            }
        }

        return $rows;
    }

    /**
     * @return list<string> the ids a file field (one id) or a file list (a list) holds
     */
    private static function fileIds(mixed $value): array
    {
        return array_values(array_filter(\is_array($value) ? $value : [$value], \is_string(...)));
    }

    /**
     * The correlated subquery listing the file ids of a file list, joined by ",", in their
     * order; NULL when there are none. No join on core.file, which belongs to the File module:
     * withFiles() looks the files up through it.
     */
    private function fileIdList(ObjectDefinitionDto $object, FieldDefinitionDto $field): string
    {
        return \sprintf(
            "(SELECT STRING_AGG(CAST(%1\$s.%2\$s AS TEXT), ',' ORDER BY %1\$s.%3\$s) %4\$s)",
            $this->table->quote(self::LINK_ALIAS),
            $this->table->quote('target_id'),
            $this->table->quote('position'),
            $this->fileListFrom($object, $field),
        );
    }

    /**
     * FROM and WHERE of a subquery on the files of the current row in a file list; the link
     * table is aliased "l".
     */
    private function fileListFrom(ObjectDefinitionDto $object, FieldDefinitionDto $field): string
    {
        return \sprintf(
            'FROM %s %s WHERE %s.%s = %s',
            $this->table->fileListTable($object, $field),
            $this->table->quote(self::LINK_ALIAS),
            $this->table->quote(self::LINK_ALIAS),
            $this->table->quote('record_id'),
            $this->table->column('id', self::ALIAS),
        );
    }

    private function isFile(FieldDefinitionDto $field): bool
    {
        return WidgetKind::Media === $this->fieldTypes->get($field->type)->widget($field->settings)->kind;
    }

    private function isTags(FieldDefinitionDto $field): bool
    {
        return WidgetKind::Tags === $this->fieldTypes->get($field->type)->widget($field->settings)->kind;
    }

    public function labelsInUse(ObjectDefinitionDto $object, string $fieldName, int $limit, ?string $containing = null): array
    {
        $field = $this->readableField($object, $fieldName);
        if (!$this->isTags($field)) {
            throw new \InvalidArgumentException(\sprintf('Field "%s" of "%s" holds no labels.', $fieldName, $object->name));
        }
        // One spelling per label ignoring case, the first in the order of the code points.
        $term = null === $containing ? '' : trim($containing);
        $labels = $this->connection->fetchFirstColumn(\sprintf(
            'SELECT MIN(%1$s) FROM %2$s %3$s CROSS JOIN LATERAL jsonb_array_elements_text(%4$s) %1$s WHERE %5$s IS NULL%8$s%7$s GROUP BY LOWER(%1$s) ORDER BY LOWER(%1$s) LIMIT %6$d',
            $this->table->quote(self::LABEL_ALIAS),
            $this->table->table($object),
            $this->table->quote(self::ALIAS),
            $this->table->column($field->columnName, self::ALIAS),
            $this->table->column('deleted_at', self::ALIAS),
            max(0, $limit),
            '' === $term ? '' : ' AND LOWER('.$this->table->quote(self::LABEL_ALIAS).') LIKE :term',
            // The labels of the rows the reader may read only: the others' are their data.
            $this->table->andReadable($object, self::ALIAS),
        ), '' === $term ? [] : ['term' => '%'.RecordTable::escapeLike(mb_strtolower($term)).'%']);

        return array_values(array_filter($labels, \is_string(...)));
    }

    /**
     * "A label of the field matches" (RecordSearchTerm::anyLabel()).
     */
    private function anyLabel(FieldDefinitionDto $field, string $condition): string
    {
        return $this->searchTerm->anyLabel($field, $condition);
    }

    /**
     * The correlated subqueries listing the live records linked to the row by a many-to-many
     * field: their labels joined by ", " and their ids joined by ",", both in the order of the
     * labels (then of the ids); NULL when there are none. A record whose label is empty is named
     * as RecordLabels::fallback() names it, and so is every record of an object the user may not
     * read, or out of their read scope: its label is its own data.
     *
     * @return array{string, string} [labels, ids]
     */
    private function linkLists(ObjectDefinitionDto $object, FieldDefinitionDto $field): array
    {
        $target = $this->metadata->getObject((string) $field->target());
        $labelField = $this->table->mayRead($target->name) ? $this->labels->fieldFor($target) : null;
        $id = $this->table->column('id', self::LINKED_ALIAS);
        $fallback = \sprintf("'#' || LEFT(CAST(%s AS TEXT), 8)", $id);
        $label = null === $labelField
            ? $fallback
            : \sprintf("COALESCE(NULLIF(%s, ''), %s)", $this->table->asText($labelField, self::LINKED_ALIAS), $fallback);
        $readable = $this->table->andReadable($target, self::LINKED_ALIAS);
        if ('' !== $readable) {
            $label = \sprintf('CASE WHEN TRUE%s THEN %s ELSE %s END', $readable, $label, $fallback);
        }
        $from = $this->linkedFrom($object, $field);
        $order = \sprintf('ORDER BY %s, %s', $label, $id);

        return [
            \sprintf('(SELECT STRING_AGG(%s, %s %s) %s)', $label, $this->connection->quote(self::LINK_LABEL_SEPARATOR), $order, $from),
            \sprintf("(SELECT STRING_AGG(CAST(%s AS TEXT), ',' %s) %s)", $id, $order, $from),
        ];
    }

    /**
     * FROM and WHERE of a subquery on the live records linked to the current row by a
     * many-to-many field (RecordSearchTerm::linkedFrom()).
     */
    private function linkedFrom(ObjectDefinitionDto $object, FieldDefinitionDto $field): string
    {
        return $this->searchTerm->linkedFrom($object, $field);
    }

    /**
     * @return array<string, array{string, ObjectDefinitionDto, FieldDefinitionDto|null}> field name => [alias, target, label field]
     */
    private function relationJoins(ObjectDefinitionDto $object): array
    {
        $joins = [];
        foreach ($object->fields as $name => $field) {
            $relation = $field->relation();
            if (null !== $relation) {
                $target = $this->metadata->getObject($relation->target);
                $joins[$name] = ['r'.\count($joins), $target, $this->table->mayRead($target->name) ? $this->labels->fieldFor($target) : null];
            }
        }

        return $joins;
    }

    private function object(GridQuery $query): ObjectDefinitionDto
    {
        $name = \is_array($query->source) ? ($query->source['object'] ?? null) : null;
        if (!\is_string($name)) {
            throw new \InvalidArgumentException('The record grid source expects dataConfig()["model"] = ["object" => "<name>"].');
        }

        return $this->metadata->getObject($name);
    }

    private function filtered(ObjectDefinitionDto $object, GridQuery $query): QueryBuilder
    {
        // The rows out of the reader's scope are as good as deleted: not counted, not exported.
        $qb = $this->connection->createQueryBuilder()
            ->from($this->table->table($object), $this->table->quote(self::ALIAS))
            ->where($this->table->column('deleted_at', self::ALIAS).' IS NULL'.$this->table->andReadable($object, self::ALIAS));

        $virtual = $this->virtualColumns($object, $query);
        foreach ($query->criteria as $index => $criterion) {
            if (isset($virtual[$criterion->attribute])) {
                // The text of a virtual column: its fields joined by spaces (CONCAT_WS skips the
                // empty ones), close to how it reads.
                $this->applyTextCriterion($qb, \sprintf("CONCAT_WS(' ', %s)", implode(', ', $virtual[$criterion->attribute])), $criterion, 'c'.$index);
                continue;
            }
            $field = $this->readableField($object, $criterion->attribute);
            if (null !== $field->manyToMany()) {
                $this->applyLinkCriterion($qb, $object, $field, $criterion, 'c'.$index);
                continue;
            }
            if ($this->isFile($field)) {
                $this->applyFileCriterion($qb, $object, $field, $criterion);
                continue;
            }
            if ($this->isTags($field)) {
                $this->applyTagsCriterion($qb, $object, $field, $criterion, 'c'.$index);
                continue;
            }
            $this->applyCriterion($qb, $object, $field, $criterion, 'c'.$index);
        }

        $term = null !== $query->searchTerm ? trim($query->searchTerm) : '';
        if ('' !== $term && [] !== $query->searchFields) {
            $this->applySearch($qb, $object, $term, $query->searchFields);
        }

        return $qb;
    }

    /**
     * The object's search of the term (RecordSearchTerm): the API's ?q= matches the same.
     *
     * @param list<string> $fields
     */
    private function applySearch(QueryBuilder $qb, ObjectDefinitionDto $object, string $term, array $fields): void
    {
        [$conditions, $params] = $this->searchTerm->conditions($object, $term, $fields);
        foreach ($conditions as $condition) {
            $qb->andWhere($condition);
        }
        foreach ($params as $name => $value) {
            $qb->setParameter($name, $value);
        }
    }

    /**
     * The virtual columns of the grid view (GridQuery::$source["virtual"]): name => the text
     * expressions of their fields, each resolved against the object like any attribute.
     *
     * @return array<string, list<string>>
     */
    private function virtualColumns(ObjectDefinitionDto $object, GridQuery $query): array
    {
        $virtual = [];
        $declared = \is_array($query->source) && \is_array($query->source['virtual'] ?? null) ? $query->source['virtual'] : [];
        foreach ($declared as $name => $fields) {
            if (\is_string($name) && \is_array($fields) && [] !== $fields) {
                $virtual[$name] = array_values(array_map(
                    fn (mixed $field): string => $this->table->asText($this->columnField($object, \is_string($field) ? $field : ''), self::ALIAS),
                    $fields,
                ));
            }
        }

        return $virtual;
    }

    /**
     * A many-to-many field matches the records linked to any of the given ids (the relation
     * filter sends one id, or a list of them). A value that is no id matches nothing.
     */
    private function applyLinkCriterion(QueryBuilder $qb, ObjectDefinitionDto $object, FieldDefinitionDto $field, FilterCriterion $criterion, string $param): void
    {
        if (!\in_array($criterion->operator, [FilterOperator::Eq, FilterOperator::In], true)) {
            throw new \InvalidArgumentException(\sprintf('Field "%s" of "%s" is many-to-many: it is filtered by the records it links to, not with "%s".', $field->name, $object->name, $criterion->operator->value));
        }
        $ids = $this->keys($field, $criterion->value);
        if ([] === $ids) {
            $qb->andWhere('1 = 0');

            return;
        }
        $links = $this->table->links($object, $field);
        $qb->andWhere(\sprintf(
            'EXISTS (SELECT 1 %s AND %s.%s IN (:%s))',
            $this->linkedFrom($object, $field),
            $this->table->quote(self::LINK_ALIAS),
            $links->targetColumn,
            $param,
        ))->setParameter($param, $ids, ArrayParameterType::STRING);
    }

    /**
     * The keys of the field's target among some filter values (one, or a list), in their
     * canonical text, each once; the others left out.
     *
     * @return list<string>
     */
    private function keys(FieldDefinitionDto $field, mixed $value): array
    {
        $keyType = $this->table->targetKeyType($field) ?? KeyType::Uuid;
        $ids = [];
        foreach (\is_array($value) ? $value : [$value] as $item) {
            $id = \is_string($item) || \is_int($item) ? $keyType->normalize($item) : null;
            if (null !== $id) {
                $ids[$id] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * A file field matches the records that hold a file (true) or hold none (false): its column
     * is the id of a file, with nothing to compare but its presence. A file list matches when
     * its link table has a row for the record, or none.
     */
    private function applyFileCriterion(QueryBuilder $qb, ObjectDefinitionDto $object, FieldDefinitionDto $field, FilterCriterion $criterion): void
    {
        if (FilterOperator::Eq !== $criterion->operator || !\is_bool($criterion->value)) {
            throw new \InvalidArgumentException(\sprintf('Field "%s" of "%s" is a file: it is filtered on whether it holds one (true or false), not with "%s".', $field->name, $object->name, $criterion->operator->value));
        }
        if (null !== $field->fileList()) {
            $qb->andWhere(\sprintf('%sEXISTS (SELECT 1 %s)', $criterion->value ? '' : 'NOT ', $this->fileListFrom($object, $field)));

            return;
        }
        $qb->andWhere(\sprintf('%s IS %sNULL', $this->table->column($field->columnName, self::ALIAS), $criterion->value ? 'NOT ' : ''));
    }

    /**
     * A tags field matches the records holding a label, ignoring case: one (Eq), any of a list
     * (In), or one containing, starting or ending with a text (Contains, StartsWith, EndsWith;
     * NotContains: none does). Eq with true or false matches the records holding a label, or
     * none: no label at all is stored as null.
     */
    private function applyTagsCriterion(QueryBuilder $qb, ObjectDefinitionDto $object, FieldDefinitionDto $field, FilterCriterion $criterion, string $param): void
    {
        $value = $criterion->value;
        if (FilterOperator::Eq === $criterion->operator && \is_bool($value)) {
            $qb->andWhere(\sprintf('%s IS %sNULL', $this->table->column($field->columnName, self::ALIAS), $value ? 'NOT ' : ''));

            return;
        }
        $like = $this->likePattern($criterion->operator);
        if (null !== $like) {
            $match = $this->anyLabel($field, '%s LIKE :'.$param);
            $qb->andWhere(FilterOperator::NotContains === $criterion->operator ? 'NOT '.$match : $match)
                ->setParameter($param, $like[0].RecordTable::escapeLike($this->lower($value)).$like[1]);

            return;
        }
        if (!\in_array($criterion->operator, [FilterOperator::Eq, FilterOperator::In], true)) {
            throw new \InvalidArgumentException(\sprintf('Field "%s" of "%s" holds labels: it is filtered by the labels it holds, not with "%s".', $field->name, $object->name, $criterion->operator->value));
        }
        $labels = array_values(array_unique(array_map($this->lower(...), \is_array($value) ? $value : [$value])));
        if ([] === $labels) {
            $qb->andWhere('1 = 0');

            return;
        }
        $qb->andWhere($this->anyLabel($field, '%s IN (:'.$param.')'))
            ->setParameter($param, $labels, ArrayParameterType::STRING);
    }

    private function applyCriterion(QueryBuilder $qb, ObjectDefinitionDto $object, FieldDefinitionDto $field, FilterCriterion $criterion, string $param): void
    {
        // A rollup: its subquery, compared as a number or a date.
        if (null !== $field->rollup() && !$this->isText($criterion)) {
            $type = $this->table->typeOf($field);
            $value = $criterion->value;
            if (\in_array($type, [Types::INTEGER, Types::DECIMAL], true)) {
                $this->compare($qb, $this->table->valueExpression($object, $field, self::ALIAS), $criterion->operator, $param, \is_array($value) ? array_map($this->string(...), $value) : $this->string($value), 'CAST(:%s AS NUMERIC)', Types::STRING);
            } else {
                $this->compare($qb, $this->table->valueExpression($object, $field, self::ALIAS), $criterion->operator, $param, $value, ':%s', $type);
            }

            return;
        }
        if ($this->isText($criterion)) {
            // Text comparison: the column (cast to text when needed) against a string.
            $this->applyTextCriterion($qb, $this->table->asText($field, self::ALIAS), $criterion, $param);

            return;
        }

        $column = $this->table->column($field->columnName, self::ALIAS);
        $type = $this->table->typeOf($field);
        // A relation compares keys of its target: a value that is none matches nothing (and
        // would fail the query).
        if (null !== $field->relation() && null !== $criterion->value && \in_array($criterion->operator, [FilterOperator::Eq, FilterOperator::Neq, FilterOperator::In], true)) {
            $ids = $this->keys($field, $criterion->value);
            if ([] === $ids) {
                $qb->andWhere(FilterOperator::Neq === $criterion->operator ? '1 = 1' : '1 = 0');

                return;
            }
            $this->compare($qb, $column, $criterion->operator, $param, \is_array($criterion->value) ? $ids : $ids[0], ':%s', \is_array($criterion->value) ? Types::STRING : $type);

            return;
        }
        // Numbers come as int or float: compare as NUMERIC, so "age > 3.5" is not truncated to 3.
        if (\in_array($type, [Types::INTEGER, Types::DECIMAL], true)) {
            $value = \is_array($criterion->value) ? array_map($this->string(...), $criterion->value) : $this->string($criterion->value);
            $this->compare($qb, $column, $criterion->operator, $param, $value, 'CAST(:%s AS NUMERIC)', Types::STRING);

            return;
        }

        // A date and time is compared in UTC, the database's time: the bounds picked in the
        // filter ("from the 12th", "to the 14th, 23:59:59") are the user's days, in their zone.
        $value = Types::DATETIME_IMMUTABLE === $type ? $this->fromUserZone($criterion->value) : $criterion->value;
        $this->compare($qb, $column, $criterion->operator, $param, $value, ':%s', $type);
    }

    /**
     * A filter's bound (or bounds), read on the user's clock and moved to UTC.
     */
    private function fromUserZone(mixed $value): mixed
    {
        if (\is_array($value)) {
            return array_map($this->fromUserZone(...), $value);
        }
        if (!$value instanceof \DateTimeInterface) {
            return $value;
        }

        return (new \DateTimeImmutable($value->format('Y-m-d H:i:s'), $this->formats->current()->zone()))->setTimezone(new \DateTimeZone('UTC'));
    }

    private function isText(FilterCriterion $criterion): bool
    {
        return $criterion->caseInsensitive || null !== $this->likePattern($criterion->operator);
    }

    /**
     * @return array{string, string}|null the wildcards before and after the term; null: no LIKE
     */
    private function likePattern(FilterOperator $operator): ?array
    {
        return match ($operator) {
            FilterOperator::Contains, FilterOperator::NotContains => ['%', '%'],
            FilterOperator::StartsWith => ['', '%'],
            FilterOperator::EndsWith => ['%', ''],
            default => null,
        };
    }

    /**
     * @param string $column an SQL text expression, built from whitelisted columns only
     */
    private function applyTextCriterion(QueryBuilder $qb, string $column, FilterCriterion $criterion, string $param): void
    {
        $operator = $criterion->operator;
        $like = $this->likePattern($operator);
        $value = $criterion->value;
        if ($criterion->caseInsensitive) {
            $column = 'LOWER('.$column.')';
            $value = \is_array($value) ? array_map($this->lower(...), $value) : $this->lower($value);
        }
        if (null !== $like) {
            $not = FilterOperator::NotContains === $operator ? 'NOT ' : '';
            $qb->andWhere(\sprintf('%s %sLIKE :%s', $column, $not, $param))
                ->setParameter($param, $like[0].RecordTable::escapeLike($this->string($value)).$like[1]);

            return;
        }
        $this->compare($qb, $column, $operator, $param, $value, ':%s', Types::STRING);
    }

    /**
     * @param string $placeholder sprintf pattern wrapping the parameter name, e.g. ":%s"
     */
    private function compare(QueryBuilder $qb, string $column, FilterOperator $operator, string $param, mixed $value, string $placeholder, string $type): void
    {
        $sqlOperator = match ($operator) {
            FilterOperator::Eq => '=',
            FilterOperator::Neq => '<>',
            FilterOperator::Lt => '<',
            FilterOperator::Lte => '<=',
            FilterOperator::Gt => '>',
            FilterOperator::Gte => '>=',
            default => null,
        };

        if (null !== $sqlOperator) {
            $qb->andWhere(\sprintf('%s %s %s', $column, $sqlOperator, \sprintf($placeholder, $param)))
                ->setParameter($param, $value, $type);

            return;
        }

        if (FilterOperator::In === $operator && \is_array($value)) {
            $qb->andWhere(\sprintf('%s IN (:%s)', $column, $param))
                ->setParameter($param, array_map($this->string(...), $value), ArrayParameterType::STRING);

            return;
        }

        if (FilterOperator::Between === $operator && \is_array($value) && 2 === \count($value)) {
            [$low, $high] = array_values($value);
            $qb->andWhere(\sprintf('%s BETWEEN %s AND %s', $column, \sprintf($placeholder, $param.'_low'), \sprintf($placeholder, $param.'_high')))
                ->setParameter($param.'_low', $low, $type)
                ->setParameter($param.'_high', $high, $type);

            return;
        }

        throw new \InvalidArgumentException(\sprintf('Unsupported filter operator "%s" for column %s.', $operator->value, $column));
    }

    private function sortColumn(ObjectDefinitionDto $object, string $attribute): string
    {
        if (\in_array($attribute, self::SORTABLE_SYSTEM_COLUMNS, true)) {
            return $this->table->column($attribute, self::ALIAS);
        }

        return $this->table->valueExpression($object, $this->columnField($object, $attribute), self::ALIAS);
    }

    /**
     * A readable field with a column of its own, for a search, a virtual column or a sort: a
     * many-to-many field has a set of linked records instead, with no single text or order; the
     * column of a file field holds an id, whose text and order mean nothing.
     */
    private function columnField(ObjectDefinitionDto $object, string $attribute): FieldDefinitionDto
    {
        $field = $this->readableField($object, $attribute);
        if (!$this->fieldTypes->get($field->type)->isSortable()) {
            throw new \InvalidArgumentException(\sprintf('Field "%s" of "%s" is %s: it cannot be searched, sorted on or joined in a virtual column.', $attribute, $object->name, null === $field->manyToMany() ? 'a '.$field->type : 'many-to-many'));
        }

        return $field;
    }

    /**
     * A field the grid may filter, search or sort on: a write-only one (a password hash)
     * would leak through the order or a LIKE, so it is refused like an unknown field.
     */
    /**
     * A field a filter, a sort or the search may use: one that is read. A password never is; a
     * field the user may not read isn't either, or a filter would tell its value by elimination.
     */
    private function readableField(ObjectDefinitionDto $object, string $attribute): FieldDefinitionDto
    {
        $field = $object->field($attribute);
        if ($this->table->isWriteOnly($field) || !$this->fieldAccess->canRead($object, $field)) {
            throw new \InvalidArgumentException(\sprintf('Field "%s" of "%s" cannot be read.', $attribute, $object->name));
        }

        return $field;
    }

    private function lower(mixed $value): string
    {
        return mb_strtolower($this->string($value));
    }

    private function string(mixed $value): string
    {
        return match (true) {
            \is_string($value) => $value,
            \is_int($value), \is_float($value) => (string) $value,
            \is_bool($value) => $value ? 'true' : 'false',
            default => throw new \InvalidArgumentException(\sprintf('Unsupported filter value of type %s.', get_debug_type($value))),
        };
    }
}
