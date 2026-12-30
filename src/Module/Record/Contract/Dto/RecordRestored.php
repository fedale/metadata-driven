<?php

declare(strict_types=1);

namespace App\Module\Record\Contract\Dto;

/**
 * What bringing a deleted record back did with the records deleted with it.
 */
final readonly class RecordRestored
{
    /**
     * @param int $with how many came back with it
     * @param int $left how many stay deleted: they point at another record deleted since
     */
    public function __construct(
        public int $with,
        public int $left,
    ) {
    }
}
