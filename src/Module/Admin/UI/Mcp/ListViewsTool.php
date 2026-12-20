<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Mcp;

use App\Module\Metadata\Contract\Dto\ViewDefinitionDto;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * list_views: an object's views, with their sources to change with save_view.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class ListViewsTool implements McpTool
{
    public function __construct(
        private McpModel $mcp,
    ) {
    }

    public function name(): string
    {
        return 'list_views';
    }

    public function title(): string
    {
        return 'List an object\'s views';
    }

    public function description(): string
    {
        return 'Lists the views of an object with their sources: its form layouts (kind form, HTML with {field} tokens) and its lists (kind grid, YAML columns). The default of each kind is the one shown; without one, the object\'s fields in order.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'object' => ['type' => 'string', 'description' => 'The object\'s name.', 'maxLength' => 63],
            ],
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
        $this->mcp->administrator(false);
        $object = $this->mcp->object($arguments['object']);

        return [
            'object' => $object->name,
            'views' => array_map(static fn (ViewDefinitionDto $view): array => [
                'kind' => $view->kind->value,
                'name' => $view->name,
                'default' => $view->isDefault,
                'source' => $view->source,
            ], $object->views),
        ];
    }
}
