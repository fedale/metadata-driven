<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Mcp;

use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * save_view: a view of an object made, or its source replaced.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class SaveViewTool implements McpTool
{
    public function __construct(
        private McpModel $mcp,
        private MetadataManagerInterface $manager,
    ) {
    }

    public function name(): string
    {
        return 'save_view';
    }

    public function title(): string
    {
        return 'Save a view';
    }

    public function description(): string
    {
        return 'Makes a view of an object, or replaces the source of its view of that kind and name: a form layout (kind form: HTML with {field} tokens, sanitized) or a list (kind grid: YAML columns), as a package\'s view spec.source (describe_platform) and as list_views gives them. default makes it the one shown; the first of a kind always is.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'object' => ['type' => 'string', 'description' => 'The object\'s name.', 'maxLength' => 63],
                'kind' => ['type' => 'string', 'enum' => array_map(static fn (ViewKind $kind): string => $kind->value, ViewKind::cases())],
                'name' => ['type' => 'string', 'description' => 'The view\'s name, snake_case: default, compact.', 'maxLength' => 63],
                'source' => ['type' => 'string', 'maxLength' => 262144],
                'default' => ['type' => 'boolean', 'description' => 'Make it the default of its kind.'],
            ],
            'required' => ['object', 'kind', 'name', 'source'],
            'additionalProperties' => false,
        ];
    }

    public function readOnly(): bool
    {
        return false;
    }

    public function destructive(): bool
    {
        // The source it replaces is gone.
        return true;
    }

    public function call(array $arguments): array
    {
        $this->mcp->administrator(true);
        $object = $this->mcp->object($arguments['object']);
        $kind = ViewKind::from(McpModel::text($arguments['kind']));
        $name = McpModel::text($arguments['name']);
        $this->mcp->change(fn (): string => $this->manager->saveView($object->name, $kind, $name, McpModel::text($arguments['source']), true === ($arguments['default'] ?? false)));
        $view = $this->mcp->object($object->name)->view($kind, $name);

        return ['object' => $object->name, 'kind' => $kind->value, 'name' => $name, 'default' => $view?->isDefault, 'source' => $view?->source];
    }
}
