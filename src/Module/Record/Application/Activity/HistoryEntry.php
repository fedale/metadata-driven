<?php

declare(strict_types=1);

namespace App\Module\Record\Application\Activity;

use App\Module\Record\Domain\Activity\RecordActivity;

/**
 * A line of a record's history: who, when, through what, and the changes its reader may see.
 */
final readonly class HistoryEntry
{
    /**
     * @param list<HistoryChange> $changes in the object's field order
     */
    public function __construct(
        public RecordActivity $activity,
        public array $changes,
    ) {
    }
}
