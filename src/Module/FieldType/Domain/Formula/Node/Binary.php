<?php

declare(strict_types=1);

namespace App\Module\FieldType\Domain\Formula\Node;

/**
 * Two values and an operator: + - * / % & = <> < <= > >= and or.
 */
final readonly class Binary implements Node
{
    public function __construct(
        public string $operator,
        public Node $left,
        public Node $right,
        private int $offset,
    ) {
    }

    public function offset(): int
    {
        return $this->offset;
    }
}
