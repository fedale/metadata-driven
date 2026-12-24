<?php

declare(strict_types=1);

namespace App\Module\Record\Contract;

use App\Module\Metadata\Contract\Exception\ObjectDefinitionNotFound;
use App\Module\Record\Contract\Dto\RecordAggregates;
use App\Module\Record\Contract\Dto\RecordFilter;
use App\Module\Record\Contract\Dto\RecordGrouping;
use App\Module\Record\Contract\Dto\RecordMeasure;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\Dto\RecordSearchResult;
use App\Module\Record\Contract\Dto\ReferencingGroup;
use App\Module\Record\Contract\Exception\InvalidRecordSearch;

/**
 * Read side of records; soft deleted records are never returned, nor those out of the reader's
 * scope (the read policies of their roles, docs/access.md), except by each().
 */
interface RecordFinderInterface
{
    /**
     * @throws ObjectDefinitionNotFound
     *
     * @phpstan-impure the result changes after every write
     */
    public function find(string $objectName, string $id): ?RecordOutput;

    /**
     * Most recently created records first. Filtering, sorting and paging come with the grid view.
     *
     * @return list<RecordOutput>
     *
     * @throws ObjectDefinitionNotFound
     */
    public function latest(string $objectName, int $limit = 50): array;

    /**
     * Every live record, oldest first, read in batches: for exports of any size. Every row,
     * whoever reads: a package's seeds are the table's, not a reader's share of it.
     *
     * @return iterable<RecordOutput>
     *
     * @throws ObjectDefinitionNotFound
     */
    public function each(string $objectName): iterable;

    /**
     * The live record whose field holds the value, compared as text; with a unique field, the
     * one there is. A field the user may not read is refused: the answer would tell its value.
     *
     * @throws ObjectDefinitionNotFound
     * @throws InvalidRecordSearch      a field the user may not read
     *
     * @phpstan-impure the result changes after every write
     */
    public function findBy(string $objectName, string $fieldName, string $value): ?RecordOutput;

    /**
     * The live records every filter holds for, sorted on a field (or the oldest first), the
     * first $limit of them, and how many there are in all. Text compares as written, contains and
     * the like ignore case; a field searched on holds a column (no many-to-many, file or
     * password). A filter or a sort on a field the user may not read is refused: the result
     * would tell its value by elimination.
     *
     * $after pages by keyset: the records that come after that one in the order (its id, its
     * sort value as it is now, then its creation), not counting how many come before; records
     * written between two pages neither shift nor repeat the others. The total ignores it.
     * $term is the object's search (as the grid's search box), over the fields the user may read.
     *
     * @param list<RecordFilter> $filters
     *
     * @throws ObjectDefinitionNotFound
     * @throws InvalidRecordSearch      before any query
     *
     * @phpstan-impure the result changes after every write
     */
    public function search(string $objectName, array $filters, ?string $sortField = null, bool $descending = false, int $limit = 50, ?string $after = null, ?string $term = null): RecordSearchResult;

    /**
     * The live records every filter holds for (and the search term, as search()), counted and
     * measured: in all, and for each value of a field when grouped. Only the records in the
     * reader's scope; a field they may not read is refused wherever it is named, as a filter's.
     *
     * @param list<RecordFilter>  $filters
     * @param list<RecordMeasure> $measures
     *
     * @throws ObjectDefinitionNotFound
     * @throws InvalidRecordSearch      before any query: a field that can't be measured or grouped by
     *
     * @phpstan-impure the result changes after every write
     */
    public function aggregate(string $objectName, array $filters, array $measures = [], ?RecordGrouping $grouping = null, ?string $term = null): RecordAggregates;

    /**
     * The records of an object whose relation field points at a record, oldest first.
     *
     * @return list<RecordOutput>
     *
     * @throws ObjectDefinitionNotFound
     * @throws InvalidRecordSearch      a relation the user may not read
     */
    public function findReferencing(string $objectName, string $fieldName, string $targetId): array;

    /**
     * The inverse side of every relation pointing at a record: one group per relation
     * field, each with its first $limit records.
     *
     * @return list<ReferencingGroup>
     *
     * @throws ObjectDefinitionNotFound
     */
    public function referencing(string $objectName, string $id, int $limit = 20): array;
}
