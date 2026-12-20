<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Mcp;

use App\Module\Record\UI\Api\ObjectJson;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * list_objects: the objects whose records the caller may read.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class ListObjectsTool implements McpTool
{
    public function __construct(
        private ObjectJson $objects,
    ) {
    }

    public function name(): string
    {
        return 'list_objects';
    }

    public function title(): string
    {
        return 'List objects';
    }

    public function description(): string
    {
        return 'Lists the objects of the workspace (its kinds of records, as "Company" or "Deal") whose records you may read: their name (to pass to the other tools), label and the type of their ids. Call it first.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object', 'properties' => (object) [], 'additionalProperties' => false];
    }

    public function readOnly(): bool
    {
        return true;
    }

    public function destructive(): bool
    {
        return false;
    }

    public function call(array $arguments): array
    {
        return ['objects' => array_map(ObjectJson::summary(...), $this->objects->readable())];
    }
}
