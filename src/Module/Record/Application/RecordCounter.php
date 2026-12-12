<?php

declare(strict_types=1);

namespace App\Module\Record\Application;

use App\Module\Record\Application\Grid\RecordGridSourceInterface;
use App\Module\Record\Contract\RecordCounterInterface;
use Fedale\GridviewBundle\DataSource\GridQuery;

/**
 * Counts as an object's grid does without filters.
 */
final readonly class RecordCounter implements RecordCounterInterface
{
    public function __construct(private RecordGridSourceInterface $records)
    {
    }

    public function count(string $objectName): int
    {
        return $this->records->count(new GridQuery(source: ['object' => $objectName]));
    }
}
