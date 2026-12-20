<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Mcp;

use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * add_field: a field added to an object of the installed model, its column made at once.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class AddFieldTool implements McpTool
{
    public function __construct(
        private McpModel $mcp,
        private MetadataManagerInterface $manager,
    ) {
    }

    public function name(): string
    {
        return 'add_field';
    }

    public function title(): string
    {
        return 'Add a field';
    }

    public function description(): string
    {
        return 'Adds a field to an object: a name in snake_case, a type and its settings as describe_platform lists them (a relation names its target object by name, as list_objects gives it), a label. The column is made at once, empty in the records already there.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'object' => ['type' => 'string', 'description' => 'The object\'s name.', 'maxLength' => 63],
                'name' => ['type' => 'string', 'description' => 'snake_case: close_date.', 'maxLength' => 63],
                'type' => ['type' => 'string', 'description' => 'A field type of describe_platform: text, number, date, select, relation...', 'maxLength' => 63],
                'label' => ['type' => 'string', 'maxLength' => 255],
                'required' => ['type' => 'boolean'],
                'unique' => ['type' => 'boolean'],
                'settings' => ['type' => 'object', 'description' => 'The type\'s settings, as describe_platform gives them.'],
            ],
            'required' => ['object', 'name', 'type', 'label'],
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
        $this->mcp->administrator(true);
        $object = $this->mcp->object($arguments['object']);
        $this->mcp->change(fn (): string => $this->manager->createField(
            $object->name,
            McpModel::text($arguments['name']),
            McpModel::text($arguments['type']),
            McpModel::text($arguments['label']),
            true === ($arguments['required'] ?? false),
            true === ($arguments['unique'] ?? false),
            McpModel::settings($arguments['settings'] ?? []),
        ));

        return McpModel::summary($this->mcp->object($object->name));
    }
}
