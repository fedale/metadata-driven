<?php

declare(strict_types=1);

namespace App\Module\Package\Application;

/**
 * What SeedWriter wrote.
 */
final readonly class WrittenSeeds
{
    /**
     * @param array<string, array<string, string>> $ids object id => key => id of the record
     */
    public function __construct(
        public int $count,
        public array $ids,
    ) {
    }
}
