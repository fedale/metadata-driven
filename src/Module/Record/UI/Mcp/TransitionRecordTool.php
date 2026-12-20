<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Mcp;

use App\Module\Access\Contract\RecordAction;
use App\Module\Record\Contract\RecordTransitionsInterface;
use App\Module\Record\UI\Api\RecordJson;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * transition_record: a status's transition taken, as POST …/records/<id>/transitions/<field>/<name>.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class TransitionRecordTool implements McpTool
{
    public function __construct(
        private McpRecordWrites $writes,
        private RecordTransitionsInterface $transitions,
        private RecordJson $json,
    ) {
    }

    public function name(): string
    {
        return 'transition_record';
    }

    public function title(): string
    {
        return 'Move a record along its status';
    }

    public function description(): string
    {
        return 'Takes a transition of a status field of a record (describe_object gives the status\'s states and transitions in the field\'s settings), as its button on the record\'s page: refused when the record is not in one of the states the transition starts from, or the transition\'s conditions or permissions don\'t allow it. Gives the record back.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'object' => ['type' => 'string', 'description' => 'The object\'s name, from list_objects.', 'maxLength' => 64],
                'id' => ['type' => 'string', 'description' => 'The record\'s id.', 'maxLength' => 64],
                'field' => ['type' => 'string', 'description' => 'The status field\'s name.', 'maxLength' => 64],
                'transition' => ['type' => 'string', 'description' => 'The transition\'s name.', 'maxLength' => 64],
            ],
            'required' => ['object', 'id', 'field', 'transition'],
            'additionalProperties' => false,
        ];
    }

    public function readOnly(): bool
    {
        return false;
    }

    public function destructive(): bool
    {
        // The status changed: its state before is in the history only.
        return true;
    }

    public function call(array $arguments): array
    {
        $object = $this->writes->object(McpObjects::text($arguments['object']), RecordAction::Update);
        $id = McpObjects::text($arguments['id']);
        $record = $this->writes->write(fn () => $this->transitions->apply($object->name, $id, McpObjects::text($arguments['field']), McpObjects::text($arguments['transition'])));

        return $this->json->one($object, $record);
    }
}
