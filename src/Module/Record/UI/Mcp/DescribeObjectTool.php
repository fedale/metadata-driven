<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Mcp;

use App\Module\Record\UI\Api\ObjectJson;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * describe_object: an object and the fields the caller may read.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class DescribeObjectTool implements McpTool
{
    public function __construct(
        private McpObjects $objects,
        private ObjectJson $json,
    ) {
    }

    public function name(): string
    {
        return 'describe_object';
    }

    public function title(): string
    {
        return 'Describe an object';
    }

    public function description(): string
    {
        return 'Describes an object: its fields you may read, each with its name, label, type (text, number, date, select, relation, status, ...), whether it is required, unique, computed or writable by you, the object a relation points to (target), and its settings (a select\'s options, a status\'s states). Call it before searching or reading its records.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['object' => ['type' => 'string', 'description' => 'The object\'s name, from list_objects.', 'maxLength' => 64]],
            'required' => ['object'],
            'additionalProperties' => false,
        ];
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
        return $this->json->describe($this->objects->object(McpObjects::text($arguments['object'])), $this->objects->writes());
    }
}
