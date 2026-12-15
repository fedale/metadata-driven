<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

/**
 * Where a field of a rule is in the consumer's query: its SQL expression, quoted ("t"."status").
 */
interface ColumnResolverInterface
{
    public function column(string $field): string;
}
