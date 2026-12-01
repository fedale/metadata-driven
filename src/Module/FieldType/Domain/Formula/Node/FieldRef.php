<?php

declare(strict_types=1);

namespace App\Module\FieldType\Domain\Formula\Node;

/**
 * A field of the record: {price}.
 */
final readonly class FieldRef implements Node
{
    public function __construct(
        public string $name,
        private int $offset,
    ) {
    }

    public function offset(): int
    {
        return $this->offset;
    }
}
