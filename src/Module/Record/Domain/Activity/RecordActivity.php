<?php

declare(strict_types=1);

namespace App\Module\Record\Domain\Activity;

use App\Module\Record\Contract\Dto\RecordActivityPath;
use App\Module\Record\Contract\Event\RecordWriteAction;

/**
 * A line of a record's activity: one write of it, who made it, through what, and the fields it
 * changed (docs/internal/audit-timeline-plan.md, "The table").
 */
final readonly class RecordActivity
{
    /**
     * @param string|null                $actor   the email of whoever was signed in; null: no one
     * @param list<array<string, mixed>> $changes one entry per field written, in the object's field order;
     *                                            empty for a delete
     */
    public function __construct(
        public string $id,
        public string $objectId,
        public string $objectName,
        public string $recordId,
        public RecordWriteAction $action,
        public \DateTimeImmutable $changedAt,
        public ?string $actor,
        public RecordActivityPath $path,
        public ?string $pathRef,
        public ?string $pathLabel,
        public array $changes,
    ) {
    }
}
