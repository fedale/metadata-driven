<?php

declare(strict_types=1);

namespace App\Module\FieldType\Domain\Formula\Node;

use App\Module\FieldType\Domain\Formula\FormulaType;

/**
 * A number (its digits, as written: 12, 0.5), a text, true or false, or null.
 */
final readonly class Literal implements Node
{
    public function __construct(
        public FormulaType $type,
        public string|bool|null $value,
        private int $offset,
    ) {
    }

    public function offset(): int
    {
        return $this->offset;
    }
}
