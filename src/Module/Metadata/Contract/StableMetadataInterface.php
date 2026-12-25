<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract;

/**
 * For work inside a transaction that reads the metadata many times and does not change it, such
 * as writing one record among thousands.
 */
interface StableMetadataInterface
{
    /**
     * Runs $operation, which must not change the metadata, against one state of it. Inside a
     * transaction every read of the metadata first asks the database whether it has changed: here
     * the first one asks, and its answer holds until $operation ends. Keep it short: a change
     * another transaction commits meanwhile is not seen until then.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function duringOneState(callable $operation): mixed;
}
