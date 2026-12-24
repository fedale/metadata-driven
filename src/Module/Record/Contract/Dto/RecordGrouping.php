<?php

declare(strict_types=1);

namespace App\Module\Record\Contract\Dto;

/**
 * How the records of RecordFinderInterface::aggregate() are grouped: by the values of a field, or
 * by the periods its dates fall in.
 */
final readonly class RecordGrouping
{
    /** The periods of a date, each with how PostgreSQL writes it: they sort as they follow each other. */
    public const array PERIODS = ['day' => 'YYYY-MM-DD', 'week' => 'IYYY-"W"IW', 'month' => 'YYYY-MM', 'quarter' => 'YYYY-"Q"Q', 'year' => 'YYYY'];

    /** Sorted by the group itself. */
    public const string BY_GROUP = 'group';

    /** Sorted by how many records each holds. */
    public const string BY_COUNT = 'count';

    /**
     * @param string|null $period   one of PERIODS: for a date, and only for one
     * @param string      $timezone the days of a date and time are those of this zone (IANA)
     * @param string      $sort     BY_GROUP, BY_COUNT or a measure's key; no value comes last
     * @param int         $limit    the most groups given
     * @param string|null $via      a relation field of the object: the field is then one of the record
     *                              it points at, as RecordFilter's
     */
    public function __construct(
        public string $field,
        public ?string $period = null,
        public string $timezone = 'UTC',
        public string $sort = self::BY_COUNT,
        public bool $descending = true,
        public int $limit = 50,
        public ?string $via = null,
    ) {
    }
}
