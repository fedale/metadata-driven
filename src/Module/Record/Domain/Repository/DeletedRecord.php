<?php

declare(strict_types=1);

namespace App\Module\Record\Domain\Repository;

use App\Module\Record\Contract\Dto\RecordOutput;

/**
 * A soft deleted record, as it was, and when it was deleted.
 */
final readonly class DeletedRecord
{
    public function __construct(
        public RecordOutput $record,
        public \DateTimeImmutable $deletedAt,
    ) {
    }
}
