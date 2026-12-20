<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Mcp;

use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * delete_form: a form taken out of the model. The records it made stay.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class DeleteFormTool implements McpTool
{
    public function __construct(
        private McpModel $mcp,
        private MetadataManagerInterface $manager,
    ) {
    }

    public function name(): string
    {
        return 'delete_form';
    }

    public function title(): string
    {
        return 'Delete a form';
    }

    public function description(): string
    {
        return 'Deletes a form of the model; the records it made stay. Cannot be undone: save its definition (get_form) first if it may come back.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'form' => ['type' => 'string', 'description' => 'The form\'s name.', 'maxLength' => 63],
            ],
            'required' => ['form'],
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
        $name = McpModel::text($arguments['form']);
        $this->mcp->change(fn () => $this->manager->deleteForm($name));

        return ['deleted' => $name];
    }
}
