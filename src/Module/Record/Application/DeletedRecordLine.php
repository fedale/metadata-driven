<?php

declare(strict_types=1);

namespace App\Module\Record\Application;

use App\Module\Record\Domain\Activity\RecordActivity;

/**
 * A line of the page of an object's deleted records.
 */
final readonly class DeletedRecordLine
{
    /**
     * @param RecordActivity|null $deletion  its line in the history; null once that is no longer kept
     * @param string|null         $actor     who deleted it, by their name
     * @param string|null         $pathLabel see RecordHistory::pathLabel()
     * @param bool                $mayReturn whether the user's role may bring it back
     */
    public function __construct(
        public string $id,
        public string $label,
        public \DateTimeImmutable $deletedAt,
        public ?RecordActivity $deletion,
        public ?string $actor,
        public ?string $pathLabel,
        public bool $mayReturn,
    ) {
    }
}
