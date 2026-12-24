<?php

declare(strict_types=1);

namespace App\Module\Record\Contract\Dto;

final readonly class RecordAggregates
{
    /**
     * @param RecordGroup       $total  over all the records, the groups not given included
     * @param list<RecordGroup> $groups none without a grouping
     * @param bool              $more   whether there are more groups than those given
     */
    public function __construct(
        public RecordGroup $total,
        public array $groups = [],
        public bool $more = false,
    ) {
    }
}
