<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Mcp;

use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Shared\Mcp\McpTool;
use App\Shared\Mcp\McpToolFailed;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * update_field: a field's label, some of its settings, whether it is required and unique, or who
 * reads and writes it.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class UpdateFieldTool implements McpTool
{
    public function __construct(
        private McpModel $mcp,
        private MetadataManagerInterface $manager,
    ) {
    }

    public function name(): string
    {
        return 'update_field';
    }

    public function title(): string
    {
        return 'Update a field';
    }

    public function description(): string
    {
        return 'Changes a field of an object: its label; some of its settings, the others keeping their value (those shaping the column are fixed, and an option records still hold cannot go); whether it is required or unique (refused while existing records break the rule, or while a sign-in or a workflow needs it unique); or its restriction, none (whoever reads the object reads and writes it), write (written only with the field\'s own permission) or read (read and written only with its own permissions). What is not given stays.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'object' => ['type' => 'string', 'description' => 'The object\'s name.', 'maxLength' => 63],
                'field' => ['type' => 'string', 'description' => 'The field\'s name.', 'maxLength' => 63],
                'label' => ['type' => 'string', 'maxLength' => 255],
                'settings' => ['type' => 'object', 'description' => 'The settings to change, as describe_platform gives them.'],
                'required' => ['type' => 'boolean', 'description' => 'Whether a record must have a value in it.'],
                'unique' => ['type' => 'boolean', 'description' => 'Whether no two records may share a value of it, the deleted ones counted.'],
                'restricted' => ['type' => 'string', 'enum' => ['none', ...array_map(static fn (FieldRestriction $restriction): string => $restriction->value, FieldRestriction::cases())]],
            ],
            'required' => ['object', 'field'],
            'additionalProperties' => false,
        ];
    }

    public function readOnly(): bool
    {
        return false;
    }

    public function destructive(): bool
    {
        // What it replaces is gone, and a restriction takes the field from whoever lacks its permission.
        return true;
    }

    public function call(array $arguments): array
    {
        $this->mcp->administrator(true);
        $object = $this->mcp->object($arguments['object']);
        $field = McpModel::text($arguments['field']);
        if (!$object->hasField($field)) {
            throw new McpToolFailed(\sprintf('"%s" has no field "%s".', $object->name, $field));
        }
        if (isset($arguments['label'])) {
            $this->mcp->change(fn () => $this->manager->relabelField($object->name, $field, McpModel::text($arguments['label'])));
        }
        if (isset($arguments['settings'])) {
            $this->mcp->change(fn () => $this->manager->configureFieldSettings($object->name, $field, McpModel::settings($arguments['settings'])));
        }
        if (isset($arguments['required']) || isset($arguments['unique'])) {
            $rule = static fn (string $name): ?bool => isset($arguments[$name]) ? true === $arguments[$name] : null;
            $this->mcp->change(fn () => $this->manager->changeFieldRules($object->name, $field, $rule('required'), $rule('unique')));
        }
        if (isset($arguments['restricted'])) {
            $this->mcp->change(fn () => $this->manager->restrictField($object->name, $field, FieldRestriction::tryFrom(McpModel::text($arguments['restricted']))));
        }

        return McpModel::summary($this->mcp->object($object->name));
    }
}
