<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

/**
 * A rule as a boolean SQL expression, its values bound as named parameters: put `sql` in a WHERE
 * and pass the parameters with their types (DBAL type names: "string", "boolean").
 */
final readonly class SqlCondition
{
    /**
     * @param array<string, mixed>  $parameters by name, without the colon
     * @param array<string, string> $types      by name
     */
    public function __construct(
        public string $sql,
        public array $parameters = [],
        public array $types = [],
    ) {
    }
}
