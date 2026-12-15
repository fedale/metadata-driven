<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

/**
 * The values of the variables for one run of a rule, each resolved when first read and kept:
 * evaluating a rule on a thousand records asks the provider once.
 */
final class VariableValues
{
    /** @var array<string, mixed> */
    private array $resolved = [];

    /**
     * @param \Closure(string): mixed $resolve the value of a variable by name (null when unknown
     *                                         or unset: a comparison on it then fails, see the
     *                                         evaluators)
     */
    public function __construct(private readonly \Closure $resolve)
    {
    }

    /**
     * Fixed values, for tests and for consumers resolving everything up front.
     *
     * @param array<string, mixed> $values
     */
    public static function of(array $values): self
    {
        return new self(static fn (string $name): mixed => $values[$name] ?? null);
    }

    public function get(string $name): mixed
    {
        if (!\array_key_exists($name, $this->resolved)) {
            $this->resolved[$name] = ($this->resolve)($name);
        }

        return $this->resolved[$name];
    }
}
