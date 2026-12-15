<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

/**
 * What a comparison names: a field of the record, or a variable of the context ("CURRENT_USER",
 * "CURRENT_USER.roles", "NOW"), whose value the consumer resolves when the rule runs.
 */
final readonly class Reference
{
    private function __construct(
        public bool $variable,
        public string $name,
    ) {
    }

    public static function field(string $name): self
    {
        return new self(false, $name);
    }

    public static function variable(string $name): self
    {
        return new self(true, $name);
    }
}
