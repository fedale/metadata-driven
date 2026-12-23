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
     * @param list<HistoryChange> $changes   in the object's field order
     * @param string|null         $pathLabel the path's label as its reader may see it: a cascade's record
     *                                       of an object they may not read unnamed (null)
     * @param string|null         $actor     who made the change, by name (RecordActors): the
     *                                       identifier kept, or a better name for it
     */
    public function __construct(
        public RecordActivity $activity,
        public array $changes,
        public ?string $pathLabel = null,
        public ?string $actor = null,
    ) {
    }
}
