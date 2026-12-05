<?php

declare(strict_types=1);

namespace App\Module\Record\Contract;

use App\Module\Record\Contract\Dto\RecordActivitySource;

/**
 * Names the path of the record writes of an operation, for their activity
 * (docs/internal/audit-timeline-plan.md). The innermost source wins: a workflow run by an
 * import's write is the workflow's.
 */
interface RecordActivityScopeInterface
{
    /**
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    public function within(RecordActivitySource $source, callable $operation): mixed;
}
