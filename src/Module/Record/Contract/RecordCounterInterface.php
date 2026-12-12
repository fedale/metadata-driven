<?php

declare(strict_types=1);

namespace App\Module\Record\Contract;

/**
 * How many records an object holds, the deleted ones left out: whatever the reader may open.
 */
interface RecordCounterInterface
{
    public function count(string $objectName): int;
}
