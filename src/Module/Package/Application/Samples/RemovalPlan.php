<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Samples;

/**
 * @internal used by SampleRemover
 */
final readonly class RemovalPlan
{
    /**
     * @param list<RecordKey>                                                                $deletes the records to delete, in this order
     * @param list<RecordKey>                                                                $samples the samples among them
     * @param array<string, array<string, array{id: string, prints: array<string, string>}>> $left    the samples that stay, as the installation keeps them
     */
    public function __construct(
        public SamplesReport $report,
        public array $deletes,
        public array $samples,
        public array $left,
    ) {
    }
}
