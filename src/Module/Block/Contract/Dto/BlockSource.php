<?php

declare(strict_types=1);

namespace App\Module\Block\Contract\Dto;

/**
 * A block of the workspace as its definition is written, what it names by name.
 */
final readonly class BlockSource
{
    /**
     * @param array<string, mixed> $definition the YAML's data (docs/admin.md, "Your own blocks")
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $definition,
    ) {
    }
}
