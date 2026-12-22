<?php

declare(strict_types=1);

namespace App\Module\Record\Contract\Dto;

/**
 * A column another module adds to an object's grids (RecordColumnsInterface). Its key in the
 * grid's rows is "x__<name>": a field's machine name never holds "__", so no field can clash.
 */
final readonly class RecordColumn
{
    private const string KEY_PREFIX = 'x__';

    public function __construct(
        /** Lowercase letters, digits, underscores. */
        public string $name,
        /** Translated. */
        public string $label,
    ) {
        if (1 !== preg_match('/^[a-z][a-z0-9_]*$/', $name)) {
            throw new \InvalidArgumentException(\sprintf('A record column\'s name is lowercase letters, digits and underscores: "%s" is not.', $name));
        }
    }

    public function key(): string
    {
        return self::KEY_PREFIX.$this->name;
    }
}
