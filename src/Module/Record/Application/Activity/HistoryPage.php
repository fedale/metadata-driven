<?php

declare(strict_types=1);

namespace App\Module\Record\Application\Activity;

/**
 * A page of a record's history (RecordHistory).
 */
final readonly class HistoryPage
{
    /**
     * @param list<HistoryEntry> $entries newest first
     * @param int|null           $next    where the next page starts; null: this one is the last
     */
    public function __construct(
        public array $entries,
        public ?int $next,
    ) {
    }
}
