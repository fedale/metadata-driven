<?php

declare(strict_types=1);

namespace App\Module\Record\Domain\Repository;

use App\Module\Record\Domain\Activity\RecordActivity;

/**
 * The activity of the current workspace's records (core.record_activity): a line added in the
 * transaction of each write, never changed, deleted once older than the days it is kept.
 */
interface RecordActivityLog
{
    public function add(RecordActivity $activity): void;

    /**
     * A record's lines, newest first.
     *
     * @return list<RecordActivity>
     */
    public function ofRecord(string $objectId, string $recordId, int $limit = 50, int $offset = 0): array;

    /**
     * The last deletion of each record, by record id; a record without one left out.
     *
     * @param list<string> $recordIds
     *
     * @return array<string, RecordActivity>
     */
    public function deletions(string $objectId, array $recordIds): array;

    /**
     * Deletes the lines written before $before; how many.
     */
    public function deleteOlderThan(\DateTimeImmutable $before): int;

    /**
     * Deletes the lines of an object's records; how many.
     */
    public function deleteForObject(string $objectId): int;
}
