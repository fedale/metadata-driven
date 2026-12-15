<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

/**
 * A field a rule may name: its name in the rule, its label for people, its type.
 */
final readonly class SchemaField
{
    /**
     * @param array<string, string> $choices value => label, for a choice (shown by the editor and
     *                                       in a rule's description; any value is still accepted)
     */
    public function __construct(
        public string $name,
        public string $label,
        public ValueType $type,
        public array $choices = [],
    ) {
    }
}
