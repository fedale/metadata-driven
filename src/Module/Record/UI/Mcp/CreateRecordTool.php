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
 * create_record: a new record, as POST /api/v1/objects/<object>/records.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class CreateRecordTool implements McpTool
{
    public function __construct(
        private McpRecordWrites $writes,
        private RecordManagerInterface $records,
        private RecordJson $json,
    ) {
    }

    public function name(): string
    {
        return 'create_record';
    }

    public function title(): string
    {
        return 'Create a record';
    }

    public function description(): string
    {
        return 'Creates a record of an object with the values given, by field name (describe_object lists the fields you may write and their types), and gives it back with its id. '
            .McpValues::FORMAT
            .' The same checks as the application\'s forms apply (required, unique, validation rules, workflows); a refusal says which field and why.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'object' => ['type' => 'string', 'description' => 'The object\'s name, from list_objects.', 'maxLength' => 64],
                'values' => ['type' => 'object', 'description' => 'Field name => value.'],
            ],
            'required' => ['object', 'values'],
            'additionalProperties' => false,
        ];
    }

    public function readOnly(): bool
    {
        return false;
    }

    public function destructive(): bool
    {
        return false;
    }

    public function call(array $arguments): array
    {
        $object = $this->writes->object(McpObjects::text($arguments['object']), RecordAction::Create);
        $values = $this->writes->values($object, $arguments['values']);
        $record = $this->writes->write(fn () => $this->records->create(new RecordInput($object->name, $values)));

        return $this->json->one($object, $record);
    }
}
