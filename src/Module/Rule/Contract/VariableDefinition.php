<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

/**
 * A variable a rule may name ("CURRENT_USER.roles"): upper case, a property after a dot. Its
 * label is a key of the messages domain.
 */
final readonly class VariableDefinition
{
    public const string PATTERN = '/^[A-Z][A-Z0-9_]*(\.[a-z][a-z0-9_]*)*$/';

    public function __construct(
        public string $name,
        public string $label,
        public ValueType $type,
    ) {
        if (1 !== preg_match(self::PATTERN, $name)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is no variable name: upper case letters, digits and underscores, then properties in lower case after dots.', $name));
        }
    }
}
