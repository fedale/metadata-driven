<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Contract\Dto;

/**
 * A dashboard as its definition is written, objects, fields and roles by name.
 */
final readonly class DashboardSource
{
    /**
     * @param array<string, mixed> $definition the YAML's data (docs/dashboards.md)
     */
    public function __construct(
        public string $id,
        public string $name,
        public string $label,
        public array $definition,
    ) {
    }
}
