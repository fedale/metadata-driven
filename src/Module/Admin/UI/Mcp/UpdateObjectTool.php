<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Mcp;

use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * update_object: an object's labels, or the field naming its records.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class UpdateObjectTool implements McpTool
{
    public function __construct(
        private McpModel $mcp,
        private MetadataManagerInterface $manager,
    ) {
    }

    public function name(): string
    {
        return 'update_object';
    }

    public function title(): string
    {
        return 'Update an object';
    }

    public function description(): string
    {
        return 'Changes an object of the model: its singular or plural label, or the field whose value names its records (label_field; an empty string for the default). What is not given stays.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'object' => ['type' => 'string', 'description' => 'The object\'s name.', 'maxLength' => 63],
                'label' => ['type' => 'string', 'maxLength' => 255],
                'plural' => ['type' => 'string', 'maxLength' => 255],
                'label_field' => ['type' => 'string', 'description' => 'A field\'s name, or an empty string for the default.', 'maxLength' => 63],
            ],
            'required' => ['object'],
            'additionalProperties' => false,
        ];
    }

    public function readOnly(): bool
    {
        return false;
    }

    public function destructive(): bool
    {
        // What it replaces is gone: the labels before, the label field before.
        return true;
    }

    public function call(array $arguments): array
    {
        $this->mcp->administrator(true);
        $object = $this->mcp->object($arguments['object']);
        if (isset($arguments['label']) || isset($arguments['plural'])) {
            $this->mcp->change(fn () => $this->manager->relabelObject(
                $object->name,
                isset($arguments['label']) ? McpModel::text($arguments['label']) : $object->labelSingular,
                isset($arguments['plural']) ? McpModel::text($arguments['plural']) : $object->labelPlural,
            ));
        }
        if (isset($arguments['label_field'])) {
            $field = McpModel::text($arguments['label_field']);
            $this->mcp->change(fn () => $this->manager->configureLabel($object->name, '' === $field ? null : $field));
        }

        return McpModel::summary($this->mcp->object($object->name));
    }
}
