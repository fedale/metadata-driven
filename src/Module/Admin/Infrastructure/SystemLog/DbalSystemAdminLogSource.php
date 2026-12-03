<?php

declare(strict_types=1);

namespace App\Module\Admin\Infrastructure\SystemLog;

use App\Module\Admin\Application\SystemLog\SystemAdminLogSource;
use App\Module\Preference\Contract\FormatsInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Fedale\GridviewBundle\DataSource\FilterCriterion;
use Fedale\GridviewBundle\DataSource\FilterOperator;
use Fedale\GridviewBundle\DataSource\GridQuery;

/**
 * Reads core.system_admin_log (written by the shared kernel's Monolog handler) with DBAL.
 */
final class DbalSystemAdminLogSource implements SystemAdminLogSource
{
    /** The grid's attributes and their columns: the only names that reach the SQL. */
    private const array COLUMNS = [
        'at' => 'l.at',
        'actor' => 'l.actor',
        'action' => 'l.action',
        'outcome' => 'l.outcome',
        'workspace' => 'l.workspace_slug',
    ];

    private const array TEXTS = ['actor', 'action', 'workspace'];

    public function __construct(
        private readonly Connection $connection,
        private readonly FormatsInterface $formats,
    ) {
    }

    public function count(GridQuery $query): int
    {
        return self::int($this->filtered($query)->select('COUNT(*)')->fetchOne());
    }

    public function fetch(GridQuery $query): iterable
    {
        $qb = $this->filtered($query)
            ->select('l.id', 'l.at', 'l.actor', 'l.action', 'l.outcome', 'l.workspace_slug AS workspace', 'l.subject', 'l.details', 'l.source')
            ->setFirstResult($query->offset);
        if (null !== $query->limit) {
            $qb->setMaxResults($query->limit);
        }
        foreach ($query->sort as $order) {
            $qb->addOrderBy($this->column($order->attribute), $order->direction->value);
        }
        // The newest first, and a stable order among the lines of one second.
        if ([] === $query->sort) {
            $qb->addOrderBy('l.at', 'DESC');
        }
        $qb->addOrderBy('l.id', 'DESC');

        $platform = $this->connection->getDatabasePlatform();
        $rows = [];
        foreach ($qb->fetchAllAssociative() as $row) {
            $rows[] = [
                'id' => self::int($row['id']),
                'at' => Type::getType(Types::DATETIMETZ_IMMUTABLE)->convertToPHPValue($row['at'], $platform),
                'actor' => self::string($row['actor']),
                'action' => self::string($row['action']),
                'outcome' => self::string($row['outcome']),
                'workspace' => null === $row['workspace'] ? null : self::string($row['workspace']),
                'subject' => self::json($row['subject']),
                'details' => self::json($row['details']),
                'source' => self::json($row['source']),
            ];
        }

        return $rows;
    }

    private function filtered(GridQuery $query): QueryBuilder
    {
        $qb = $this->connection->createQueryBuilder()->from('core.system_admin_log', 'l');

        foreach ($query->criteria as $i => $criterion) {
            $param = 'c'.$i;
            if ('at' === $criterion->attribute) {
                $this->compare($qb, 'l.at', $criterion->operator, $param, $this->moments($criterion->value), Types::DATETIMETZ_IMMUTABLE);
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
        return self::COLUMNS[$attribute] ?? throw new \InvalidArgumentException(\sprintf('The system admins\' log has no column "%s".', $attribute));
    }

    /**
     * A date filter's moments are wall-clock times in the reader's time zone.
     */
    private function moments(mixed $value): mixed
    {
        if ($value instanceof \DateTimeInterface) {
            return new \DateTimeImmutable($value->format('Y-m-d H:i:s'), $this->formats->current()->zone());
        }

        return \is_array($value) ? array_map($this->moments(...), $value) : $value;
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(mixed $value): array
    {
        $decoded = \is_string($value) ? json_decode($value, true) : null;
        $map = [];
        foreach (\is_array($decoded) ? $decoded : [] as $key => $item) {
            $map[(string) $key] = $item;
        }

        return $map;
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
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
