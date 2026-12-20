<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Mcp;

use App\Module\Access\Contract\RecordAction;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * delete_record: a record deleted, as DELETE /api/v1/objects/<object>/records/<id>.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class DeleteRecordTool implements McpTool
{
    public function __construct(
        private McpRecordWrites $writes,
        private RecordManagerInterface $records,
    ) {
    }

    public function name(): string
    {
        return 'delete_record';
    }

    public function title(): string
    {
        return 'Delete a record';
    }

    public function description(): string
    {
        return 'Deletes a record, for good. What points to it follows its relations\' rules: records of other objects deleted with it (cascade), their relation emptied, or the delete refused while they exist. Ask the person before calling it.';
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
        return false;
    }

    public function destructive(): bool
    {
        return true;
    }

    public function call(array $arguments): array
    {
        $object = $this->writes->object(McpObjects::text($arguments['object']), RecordAction::Delete);
        $id = McpObjects::text($arguments['id']);
        $this->writes->write(fn () => $this->records->delete($object->name, $id));

        return ['deleted' => true, 'object' => $object->name, 'id' => $id];
    }
}
