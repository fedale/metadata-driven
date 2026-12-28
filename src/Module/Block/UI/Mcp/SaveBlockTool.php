<?php

declare(strict_types=1);

namespace App\Module\Block\UI\Mcp;

use App\Module\Block\Application\BlockAdministration;
use App\Module\Block\Domain\Model\Block;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * save_block: a block made, or its definition replaced.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class SaveBlockTool implements McpTool
{
    public function __construct(
        private McpBlocks $mcp,
        private BlockAdministration $administration,
    ) {
    }

    public function name(): string
    {
        return 'save_block';
    }

    public function title(): string
    {
        return 'Save a block';
    }

    public function description(): string
    {
        return 'Makes a block, or replaces the definition of the one of that name: its YAML definition, as get_block gives it and describe_platform explains (blocks), objects, forms, dashboards and roles by name. Everything wrong is told at once and nothing is saved. A name is set once. A new block is in no region: a person places it on the layout page, whose address comes back, or a {block:name} token in a form or in a text does. One in a region already changes at once, for everyone.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'block' => ['type' => 'string', 'description' => 'Its name, snake_case.', 'maxLength' => Block::MAX_NAME_LENGTH],
                'definition' => ['type' => 'string', 'description' => 'Its YAML definition.', 'maxLength' => McpBlocks::MAX_DEFINITION],
            ],
            'required' => ['block', 'definition'],
            'additionalProperties' => false,
        ];
    }

    public function readOnly(): bool
    {
        return false;
    }

    public function destructive(): bool
    {
        // The definition it replaces is gone.
        return true;
    }

    public function call(array $arguments): array
    {
        $this->mcp->administrator(true);
        $name = \is_string($arguments['block']) ? $arguments['block'] : '';
        $definition = \is_string($arguments['definition']) ? $arguments['definition'] : '';
        $block = $this->administration->find($name);
        $id = $this->mcp->checked(function () use ($name, $definition, $block): string {
            if (null === $block) {
                return $this->administration->create($name, $definition)->id;
            }
            $this->administration->update($block, $definition);

            return $block->id;
        });

        return ['name' => $name, 'made' => null === $block, 'places' => $this->mcp->places($id), 'layout' => $this->mcp->layoutAddress()];
    }
}
