<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Mcp;

use App\Module\Access\Contract\RecordAction;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Record\UI\Api\RecordJson;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * update_record: the values given of a record changed, as PATCH /api/v1/objects/<object>/records/<id>.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class UpdateRecordTool implements McpTool
{
    public function __construct(
        private McpRecordWrites $writes,
        private RecordManagerInterface $records,
        private RecordJson $json,
    ) {
    }

    public function name(): string
    {
        return 'update_record';
    }

    public function title(): string
    {
        return 'Update a record';
    }

    public function description(): string
    {
        return 'Changes the values given of a record, by field name; the others stay as they are. Gives the record back. '
            .McpValues::FORMAT
            .' The previous values are kept in the record\'s history (record_history).';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'object' => ['type' => 'string', 'description' => 'The object\'s name, from list_objects.', 'maxLength' => 64],
                'id' => ['type' => 'string', 'description' => 'The record\'s id.', 'maxLength' => 64],
                'values' => ['type' => 'object', 'description' => 'Field name => new value.'],
            ],
            'required' => ['object', 'id', 'values'],
            'additionalProperties' => false,
        ];
    }

    public function readOnly(): bool
    {
        return false;
    }

    public function destructive(): bool
    {
        // Values overwritten: not only added.
        return true;
    }

    public function call(array $arguments): array
    {
        $object = $this->writes->object(McpObjects::text($arguments['object']), RecordAction::Update);
        $values = $this->writes->values($object, $arguments['values']);
        $id = McpObjects::text($arguments['id']);
        $record = $this->writes->write(fn () => $this->records->update($id, new RecordInput($object->name, $values)));

        return $this->json->one($object, $record);
    }
}
