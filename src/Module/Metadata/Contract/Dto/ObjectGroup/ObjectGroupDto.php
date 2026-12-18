<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract\Dto\ObjectGroup;

final readonly class ObjectGroupDto
{
    /**
     * @param list<string> $objectIds archived objects included
     */
    public function __construct(
        public string $id,
        /** Unique in the workspace, fixed once created. */
        public string $name,
        public string $label,
        public array $objectIds,
    ) {
    }
}
