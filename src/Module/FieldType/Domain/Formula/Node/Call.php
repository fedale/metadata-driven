<?php

declare(strict_types=1);

namespace App\Module\FieldType\Domain\Formula\Node;

/**
 * A function and its arguments: round({net}, 2). Its name in lower case.
 */
final readonly class Call implements Node
{
    /**
     * @param list<Node> $arguments
     */
    public function __construct(
        public string $name,
        public array $arguments,
        private int $offset,
    ) {
    }

    public function offset(): int
    {
        return $this->offset;
    }
}
