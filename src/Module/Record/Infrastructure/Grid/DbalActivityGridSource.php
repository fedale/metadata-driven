<?php

declare(strict_types=1);

namespace App\Module\Record\Infrastructure\Grid;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Preference\Contract\FormatsInterface;
use App\Module\Record\Application\Activity\ActivityGridSource;
use App\Module\Record\Application\Activity\RecordHistory;
use App\Module\Record\Application\FieldAccess;
use App\Module\Record\Contract\Dto\RecordActivityPath;
use App\Module\Record\Contract\Event\RecordWriteAction;
use App\Module\Record\Contract\RecordLookupInterface;
use App\Module\Record\Domain\Activity\RecordActivity;
use App\Module\Record\Infrastructure\Dbal\RecordScopeSql;
use App\Module\Record\Infrastructure\Dbal\RecordTable;
use App\Shared\Database\WorkspaceScope;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Types;
use Fedale\GridviewBundle\DataSource\FilterCriterion;
use Fedale\GridviewBundle\DataSource\FilterOperator;
use Fedale\GridviewBundle\DataSource\GridQuery;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Reads core.record_activity with DBAL. What the reader may not read is left out in the query
 * itself, so that the counts and the pages hold: the objects they may not read, the records out
 * of their read scope (deleted ones too, judged on their last values), and the updates whose
 * fields are all ones they may not read (or gone since).
 *
 * What the reader may read is worked out once per request: reset() forgets it before the next
 * request of a worker (FrankenPHP's worker mode), which is another reader's, maybe in another
 * workspace.
 */
final class DbalActivityGridSource implements ActivityGridSource, ResetInterface
{
    /** The grid's attributes and their columns: the only names that reach the SQL. */
    private const array COLUMNS = [
        'at' => 'a.changed_at',
        'object' => 'a.object_name',
        'action' => 'a.action',
        'actor' => 'a.actor',
        'path' => 'a.path',
        // The label as the reader may see it (pathLabel()): no filter nor search finds a hidden one.
        'pathLabel' => null,
    ];

    private const array TEXTS = ['actor', 'pathLabel'];

    /** @var array{array<string, ObjectDefinitionDto>, array<string, FieldDefinitionDto>}|null the readable objects by id, their readable fields by id */
    private ?array $readable = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly FormatsInterface $formats,
        // The labels in the reader's language.
        #[Target('localizedMetadata')]
        private readonly MetadataRegistryInterface $metadata,
        private readonly AccessCheckerInterface $access,
        private readonly FieldAccess $fields,
        private readonly RecordLookupInterface $lookup,
        private readonly RecordHistory $history,
        private readonly RecordTable $table,
        private readonly RecordScopeSql $scopes,
    ) {
    }

    public function count(GridQuery $query): int
    {
        $count = $this->filtered($query)->select('COUNT(*)')->fetchOne();

        return is_numeric($count) ? (int) $count : 0;
    }

    public function fetch(GridQuery $query): iterable
    {
        $qb = $this->filtered($query)
            ->select('a.id', 'a.object_id', 'a.object_name', 'a.record_id', 'a.action', 'a.changed_at', 'a.actor', 'a.path', 'a.path_ref', $this->pathLabel().' AS path_label', 'a.changes')
            ->setFirstResult($query->offset);
        if (null !== $query->limit) {
            $qb->setMaxResults($query->limit);
        }
        foreach ($query->sort as $order) {
            $qb->addOrderBy($this->column($order->attribute), $order->direction->value);
        }
        // The newest first, and a stable order among the lines of one moment.
        if ([] === $query->sort) {
            $qb->addOrderBy('a.changed_at', 'DESC');
        }
        $qb->addOrderBy('a.id', 'DESC');

        [$objects, $fields] = $this->readable();
        $lines = [];
        $ids = [];
        foreach ($qb->fetchAllAssociative() as $row) {
            $object = $objects[self::string($row['object_id'])] ?? null;
            if (null === $object) {
                continue;
            }
            $line = $this->line($row);
            $lines[] = [$object, $line];
            $ids[$object->name][] = $line->recordId;
        }
        $labels = [];
        foreach ($ids as $name => $recordIds) {
            $labels[$name] = $this->lookup->labels($name, array_values(array_unique($recordIds)));
        }

        $rows = [];
        foreach ($lines as [$object, $line]) {
            $changed = [];
            foreach ($line->changes as $change) {
                $field = $fields[\is_string($change['field'] ?? null) ? $change['field'] : ''] ?? null;
                if (null !== $field) {
                    $changed[] = $field->label;
                }
            }
            $rows[] = [
                'id' => $line->id,
                'at' => $line->changedAt,
                'object' => $object->name,
                'objectLabel' => $object->labelSingular,
                'recordId' => $line->recordId,
                'recordLabel' => $labels[$object->name][$line->recordId] ?? null,
                'action' => $line->action->value,
                'actor' => $line->actor,
                'path' => $line->path->value,
                'pathLabel' => $line->pathLabel,
                'fields' => $changed,
            ];
        }

        return $rows;
    }

    private function filtered(GridQuery $query): QueryBuilder
    {
        [$objects, $fields] = $this->readable();
        $qb = $this->connection->createQueryBuilder()->from('core.record_activity', 'a')
            ->where('a.workspace_id = '.WorkspaceScope::CURRENT);
        if ([] === $objects) {
            return $qb->andWhere('1 = 0');
        }
        $qb->andWhere('a.object_id IN (:objects)')->setParameter('objects', array_keys($objects), ArrayParameterType::STRING);
        foreach ($objects as $id => $object) {
            // Not deleted_at: the lines of a deleted record are the reader's when its row was.
            $rows = $this->scopes->readable($object, 'r');
            if (null !== $rows) {
                $qb->andWhere(\sprintf(
                    '(a.object_id <> %s OR a.record_id IN (SELECT CAST(%s AS TEXT) FROM %s %s WHERE %s))',
                    $this->connection->quote((string) $id),
                    $this->table->column('id', 'r'),
                    $this->table->table($object),
                    $this->table->quote('r'),
                    $rows,
                ));
            }
        }
        // An update shows when it changed a field the reader may read; a create or a delete always.
        $qb->andWhere(\sprintf("(a.action <> '%s'%s)", RecordWriteAction::Update->value, [] === $fields ? '' : " OR EXISTS (SELECT 1 FROM jsonb_array_elements(a.changes) e WHERE e->>'field' IN (:fields))"));
        if ([] !== $fields) {
            $qb->setParameter('fields', array_map(strval(...), array_keys($fields)), ArrayParameterType::STRING);
        }

        foreach ($query->criteria as $i => $criterion) {
            $param = 'c'.$i;
            if ('at' === $criterion->attribute) {
                $this->compare($qb, 'a.changed_at', $criterion->operator, $param, $this->moments($criterion->value), Types::DATETIME_IMMUTABLE);
                continue;
            }
            $this->applyText($qb, $this->column($criterion->attribute), $criterion, $param);
        }

        $term = trim($query->searchTerm ?? '');
        if ('' !== $term) {
            $or = [];
            foreach ($query->searchFields as $field) {
                if (\in_array($field, self::TEXTS, true)) {
                    $or[] = \sprintf('LOWER(%s) LIKE :search', $this->column($field));
                }
            }
            if ([] !== $or) {
                $qb->andWhere('('.implode(' OR ', $or).')')->setParameter('search', '%'.self::escapeLike(mb_strtolower($term)).'%');
            }
        }

        return $qb;
    }

    public function reset(): void
    {
        $this->readable = null;
    }

    /**
     * The objects whose records the reader may read, and of those the fields they may read.
     *
     * @return array{array<string, ObjectDefinitionDto>, array<string, FieldDefinitionDto>}
     */
    private function readable(): array
    {
        if (null === $this->readable) {
            $objects = [];
            $fields = [];
            foreach ($this->metadata->allObjects() as $object) {
                if (!$this->access->canRecords($object->name, RecordAction::Read)) {
                    continue;
                }
                $objects[$object->id] = $object;
                foreach ($object->fields as $field) {
                    if ($this->fields->canRead($object, $field)) {
                        $fields[$field->id] = $field;
                    }
                }
            }
            $this->readable = [$objects, $fields];
        }

        return $this->readable;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function line(array $row): RecordActivity
    {
        $changes = [];
        $decoded = json_decode(self::string($row['changes']), true);
        foreach (\is_array($decoded) ? $decoded : [] as $change) {
            if (\is_array($change)) {
                $changes[] = array_combine(array_map(strval(...), array_keys($change)), array_values($change));
            }
        }

        return new RecordActivity(
            self::string($row['id']),
            self::string($row['object_id']),
            self::string($row['object_name']),
            self::string($row['record_id']),
            RecordWriteAction::from(self::string($row['action'])),
            new \DateTimeImmutable(self::string($row['changed_at'])),
            null === $row['actor'] ? null : self::string($row['actor']),
            RecordActivityPath::from(self::string($row['path'])),
            null === $row['path_ref'] ? null : self::string($row['path_ref']),
            null === $row['path_label'] ? null : self::string($row['path_label']),
            $changes,
        );
    }

    private function applyText(QueryBuilder $qb, string $column, FilterCriterion $criterion, string $param): void
    {
        $value = $criterion->value;
        if ($criterion->caseInsensitive) {
            $column = 'LOWER('.$column.')';
            $value = \is_array($value) ? array_map(static fn (mixed $v): string => mb_strtolower(self::string($v)), $value) : mb_strtolower(self::string($value));
        }
        $like = match ($criterion->operator) {
            FilterOperator::Contains, FilterOperator::NotContains => ['%', '%'],
            FilterOperator::StartsWith => ['', '%'],
            FilterOperator::EndsWith => ['%', ''],
            default => null,
        };
        if (null !== $like) {
            $not = FilterOperator::NotContains === $criterion->operator ? 'NOT ' : '';
            $qb->andWhere(\sprintf('%s %sLIKE :%s', $column, $not, $param))
                ->setParameter($param, $like[0].self::escapeLike(self::string($value)).$like[1]);

            return;
        }
        $this->compare($qb, $column, $criterion->operator, $param, $value, Types::STRING);
    }

    private function compare(QueryBuilder $qb, string $column, FilterOperator $operator, string $param, mixed $value, string $type): void
    {
        $sql = match ($operator) {
            FilterOperator::Eq => '=',
            FilterOperator::Neq => '<>',
            FilterOperator::Lt => '<',
            FilterOperator::Lte => '<=',
            FilterOperator::Gt => '>',
            FilterOperator::Gte => '>=',
            default => null,
        };
        if (null !== $sql) {
            $qb->andWhere(\sprintf('%s %s :%s', $column, $sql, $param))->setParameter($param, $value, $type);

            return;
        }
        if (FilterOperator::In === $operator && \is_array($value)) {
            $qb->andWhere(\sprintf('%s IN (:%s)', $column, $param))
                ->setParameter($param, array_map(self::string(...), $value), ArrayParameterType::STRING);

            return;
        }
        if (FilterOperator::Between === $operator && \is_array($value) && 2 === \count($value)) {
            [$low, $high] = array_values($value);
            $qb->andWhere(\sprintf('%s BETWEEN :%2$s_low AND :%2$s_high', $column, $param))
                ->setParameter($param.'_low', $low, $type)
                ->setParameter($param.'_high', $high, $type);

            return;
        }

        throw new \InvalidArgumentException(\sprintf('Unsupported filter operator "%s" for column %s.', $operator->value, $column));
    }

    private function column(string $attribute): string
    {
        if (!\array_key_exists($attribute, self::COLUMNS)) {
            throw new \InvalidArgumentException(\sprintf('The records\' activity has no column "%s".', $attribute));
        }

        return self::COLUMNS[$attribute] ?? $this->pathLabel();
    }

    /**
     * The path's label as RecordHistory::pathLabel() shows it: NULL for a cascade's record the reader
     * may not read, or one that may have led to the line through a relation they may not read.
     */
    private function pathLabel(): string
    {
        [$objects] = $this->readable();
        $named = [];
        foreach ($objects as $deleted) {
            if (!$this->history->namesRecordsOf($deleted)) {
                continue;
            }
            $condition = "split_part(a.path_ref, ':', 1) = ".$this->connection->quote($deleted->name);
            $rows = $this->scopes->readable($deleted, 'p');
            if (null !== $rows) {
                $condition .= \sprintf(
                    " AND split_part(a.path_ref, ':', 2) IN (SELECT CAST(%s AS TEXT) FROM %s %s WHERE %s)",
                    $this->table->column('id', 'p'),
                    $this->table->table($deleted),
                    $this->table->quote('p'),
                    $rows,
                );
            }
            $hidden = [];
            foreach ($objects as $id => $object) {
                if ($this->history->hidesCascadeOf($object, $deleted)) {
                    $hidden[] = $this->connection->quote((string) $id);
                }
            }
            if ([] !== $hidden) {
                $condition .= \sprintf(" AND NOT (a.action = '%s' AND a.object_id IN (%s))", RecordWriteAction::Delete->value, implode(', ', $hidden));
            }
            $named[] = '('.$condition.')';
        }

        return [] === $named
            ? 'NULL'
            : \sprintf("CASE WHEN a.path <> '%s' OR %s THEN a.path_label END", RecordActivityPath::Cascade->value, implode(' OR ', $named));
    }

    /**
     * A date filter's moments are wall-clock times in the reader's time zone; the lines', the
     * server's.
     */
    private function moments(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return (new \DateTimeImmutable($value->format('Y-m-d H:i:s'), $this->formats->current()->zone()))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        }

        return \is_array($value) ? array_map($this->moments(...), $value) : $value;
    }

    private static function string(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    private static function escapeLike(string $term): string
    {
        return addcslashes($term, '\\%_');
    }
}
