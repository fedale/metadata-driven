<?php

declare(strict_types=1);

namespace App\Module\Block\Domain\Model;

/**
 * A block the workspace made, as it is kept: its machine name and the YAML it is written in
 * (docs/admin.md, "Blocks"), checked when it was saved. A layout places it by its id, which no
 * built-in block's name can be.
 */
final readonly class Block
{
    public const string NAME = '[a-z][a-z0-9_]*';
    public const int MAX_NAME_LENGTH = 63;

    public function __construct(
        public string $id,
        public string $name,
        public string $source,
    ) {
    }

    public function withSource(string $source): self
    {
        return new self($this->id, $this->name, $source);
    }
}
