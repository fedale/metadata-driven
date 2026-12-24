<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Domain\Model;

/**
 * A value a tile computes: "count", or a function of a field, "sum.amount".
 */
final readonly class TileValue
{
    public const string COUNT = 'count';

    /** @param string|null $field null for the count */
    private function __construct(
        public string $function,
        public ?string $field,
    ) {
    }

    public static function parse(string $value): ?self
    {
        if (self::COUNT === $value) {
            return new self(self::COUNT, null);
        }

        return 1 === preg_match('/^(sum|avg|min|max)\.([a-z][a-z0-9_]*)$/', $value, $parts) ? new self($parts[1], $parts[2]) : null;
    }

    public function key(): string
    {
        return null === $this->field ? $this->function : $this->function.'.'.$this->field;
    }
}
