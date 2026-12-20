<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Mcp;

use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * delete_view: a view of an object taken out of the model.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class DeleteViewTool implements McpTool
{
    public function __construct(
        private McpModel $mcp,
        private MetadataManagerInterface $manager,
    ) {
    }

    public function name(): string
    {
        return 'delete_view';
    }

    public function title(): string
    {
        return 'Delete a view';
    }

    public function description(): string
    {
        return 'Deletes a view of an object; without one of its kind, the object shows its fields in order. Cannot be undone: keep its source (list_views) first if it may come back.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'object' => ['type' => 'string', 'description' => 'The object\'s name.', 'maxLength' => 63],
                'kind' => ['type' => 'string', 'enum' => array_map(static fn (ViewKind $kind): string => $kind->value, ViewKind::cases())],
                'name' => ['type' => 'string', 'description' => 'The view\'s name.', 'maxLength' => 63],
            ],
            'required' => ['object', 'kind', 'name'],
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
        $this->mcp->administrator(true);
        $object = $this->mcp->object($arguments['object']);
        $kind = ViewKind::from(McpModel::text($arguments['kind']));
        $name = McpModel::text($arguments['name']);
        $this->mcp->change(fn () => $this->manager->deleteView($object->name, $kind, $name));

        return ['deleted' => ['object' => $object->name, 'kind' => $kind->value, 'name' => $name]];
    }
}
