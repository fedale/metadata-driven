<?php

declare(strict_types=1);

namespace App\Module\FieldType\Domain\Formula\Node;

/**
 * A minus before a number, or `not` before a condition.
 */
final readonly class Unary implements Node
{
    public function __construct(
        /** "-" or "not". */
        public string $operator,
        public Node $operand,
        private int $offset,
    ) {
    }

    public function offset(): int
    {
        return $this->offset;
    }
}
