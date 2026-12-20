<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Mcp;

use App\Module\Record\UI\Api\RecordJson;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * get_record: one record, as the REST API gives it.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class GetRecordTool implements McpTool
{
    public function __construct(
        private McpObjects $objects,
        private RecordJson $json,
    ) {
    }

    public function name(): string
    {
        return 'get_record';
    }

    public function title(): string
    {
        return 'Get a record';
    }

    public function description(): string
    {
        return 'Gives one record of an object by its id: its values (only the fields you may read), its dates, and the rows of its many-to-many fields that go through another object.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'object' => ['type' => 'string', 'description' => 'The object\'s name, from list_objects.', 'maxLength' => 64],
                'id' => ['type' => 'string', 'description' => 'The record\'s id.', 'maxLength' => 64],
            ],
            'required' => ['object', 'id'],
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
        $object = $this->objects->object(McpObjects::text($arguments['object']));

        return $this->json->one($object, $this->objects->record($object, McpObjects::text($arguments['id'])));
    }
}
