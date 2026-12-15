<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

/**
 * Conditions joined by one connector. Mixing AND and OR takes a nested group: a flat chain of
 * both would be ambiguous, so the model has none.
 */
final readonly class Group implements Rule
{
    /**
     * @param list<Rule> $rules
     */
    public function __construct(
        public Connector $connector,
        public array $rules,
    ) {
    }

    /**
     * @param list<Rule> $rules
     */
    public static function all(array $rules): self
    {
        return new self(Connector::All, $rules);
    }

    /**
     * @param list<Rule> $rules
     */
    public static function any(array $rules): self
    {
        return new self(Connector::Any, $rules);
    }
}
