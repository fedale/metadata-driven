<?php

declare(strict_types=1);

namespace App\Module\Record\Domain\Repository;

use App\Module\Access\Contract\Policy\RecordScope;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Record\Contract\Dto\RecordAggregates;
use App\Module\Record\Contract\Dto\RecordFilter;
use App\Module\Record\Contract\Dto\RecordGrouping;
use App\Module\Record\Contract\Dto\RecordMeasure;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\Dto\RecordSearchResult;
use App\Module\Record\Contract\Exception\InvalidRecordSearch;
use App\Module\Record\Domain\Exception\UniqueValueConflict;

/**
 * Storage of records in the physical object tables, of the links of their many-to-many fields
 * and of the files of their file lists in the link tables.
 *
 * insert() and update() write the columns only; the links are written by replaceLinks(), the
 * file lists by replaceFiles(). A record read back carries its links (the live linked records
 * only) and its file ids, in order.
 *
 * The reads made for someone take their scope (FieldAccess::scope()): the rows out of
 * it are left out, as if deleted. Without one every row is read: the pipeline's own reads (the
 * record before a write, the delete rules, the integrity checks) see the table as it is.
 */
interface RecordStore
{
    /**
     * @param string|null          $id     the id the application made (a UUID key); null to have the database make it
     *                                     (an integer key)
     * @param array<string, mixed> $values denormalized values keyed by field name
     *
     * @return string the id of the record written
     *
     * @throws UniqueValueConflict
     */
    public function insert(ObjectDefinitionDto $object, ?string $id, array $values, \DateTimeImmutable $now): string;

    /**
     * @param array<string, mixed> $values denormalized values of the changed fields
     *
     * @return bool false when no live record has this id
     *
     * @throws UniqueValueConflict
     */
    public function update(ObjectDefinitionDto $object, string $id, array $values, \DateTimeImmutable $now): bool;

    /**
     * @return bool false when no live record has this id
     */
    public function softDelete(ObjectDefinitionDto $object, string $id, \DateTimeImmutable $now): bool;

    /**
     * The deleted records, the last deleted first.
     *
     * @return list<DeletedRecord>
     *
     * @phpstan-impure
     */
    public function deleted(ObjectDefinitionDto $object, int $limit, int $offset = 0, ?RecordScope $scope = null): array;

    /**
     * @phpstan-impure
     */
    public function findDeleted(ObjectDefinitionDto $object, string $id, ?RecordScope $scope = null): ?DeletedRecord;

    /**
     * The records of $object whose relation $field points at $targetId, deleted at $deletedAt: those
     * the deletion of the target cascaded to, which has one time for them all.
     *
     * @return list<DeletedRecord>
     *
     * @phpstan-impure
     */
    public function deletedWith(ObjectDefinitionDto $object, FieldDefinitionDto $field, string $targetId, \DateTimeImmutable $deletedAt): array;

    /**
     * Makes a soft deleted record live again.
     *
     * @return bool false when no deleted record has this id
     *
     * @throws UniqueValueConflict another record took its values since
     */
    public function undelete(ObjectDefinitionDto $object, string $id, \DateTimeImmutable $now): bool;

    /**
     * Empties the unique columns of a soft deleted record, which the unique indexes still cover.
     */
    public function releaseUniqueValues(ObjectDefinitionDto $object, string $id): void;

    /**
     * @phpstan-impure the result changes after every write
     */
    public function find(ObjectDefinitionDto $object, string $id, ?RecordScope $scope = null): ?RecordOutput;

    /**
     * A field's stored value, its row locked until the transaction ends (FOR UPDATE).
     */
    public function lockedValue(ObjectDefinitionDto $object, string $id, FieldDefinitionDto $field): mixed;

    /**
     * @return list<RecordOutput>
     *
     * @phpstan-impure
     */
    public function latest(ObjectDefinitionDto $object, int $limit, ?RecordScope $scope = null): array;

    /**
     * See RecordFinderInterface::search().
     *
     * @param list<RecordFilter> $filters
     *
     * @throws InvalidRecordSearch
     *
     * @phpstan-impure
     */
    public function search(ObjectDefinitionDto $object, array $filters, ?string $sortField, bool $descending, int $limit, ?string $after = null, ?string $term = null, ?RecordScope $scope = null): RecordSearchResult;

    /**
     * See RecordFinderInterface::aggregate().
     *
     * @param list<RecordFilter>  $filters
     * @param list<RecordMeasure> $measures
     *
     * @throws InvalidRecordSearch
     *
     * @phpstan-impure
     */
    public function aggregate(ObjectDefinitionDto $object, array $filters, array $measures, ?RecordGrouping $grouping, ?string $term = null, ?RecordScope $scope = null): RecordAggregates;

    /**
     * The live records whose field holds one of the values, compared as text: an import
     * matching rows by key, or relation cells by a field of the target.
     *
     * @param list<string> $values
     *
     * @return array<string, string> value => record id
     */
    public function idsByValues(ObjectDefinitionDto $object, FieldDefinitionDto $field, array $values, ?RecordScope $scope = null): array;

    /**
     * Every live record, oldest first, read $batch at a time.
     *
     * @return iterable<RecordOutput>
     */
    public function each(ObjectDefinitionDto $object, int $batch = 500): iterable;

    /**
     * Makes the many-to-many $field of a record link exactly to $targetIds: the links missing are
     * added, the others removed; the links kept keep their date.
     *
     * @param list<string> $targetIds
     */
    public function replaceLinks(ObjectDefinitionDto $object, FieldDefinitionDto $field, string $recordId, array $targetIds, \DateTimeImmutable $now): void;

    /**
     * Makes the file list $field of a record hold exactly $fileIds, in this order. The files
     * left out are unlinked only: they stay in core.file for the GC.
     *
     * @param list<string> $fileIds stored files, each once
     */
    public function replaceFiles(ObjectDefinitionDto $object, FieldDefinitionDto $field, string $recordId, array $fileIds): void;

    /**
     * Ids of the live records of $object whose relation $field points at $targetId (or whose
     * many-to-many $field links to it), newest first.
     *
     * @return list<string>
     *
     * @phpstan-impure
     */
    public function referencingIds(ObjectDefinitionDto $object, FieldDefinitionDto $field, string $targetId, ?int $limit = null, ?RecordScope $scope = null): array;

    /**
     * @phpstan-impure
     */
    public function countReferencing(ObjectDefinitionDto $object, FieldDefinitionDto $field, string $targetId, ?RecordScope $scope = null): int;

    /**
     * Clears $field on the live records of $object pointing at $targetId; for a many-to-many
     * $field, removes their links to it. Either way the records count as updated.
     */
    public function clearReferences(ObjectDefinitionDto $object, FieldDefinitionDto $field, string $targetId, \DateTimeImmutable $now): void;
}
