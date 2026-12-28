<?php

declare(strict_types=1);

namespace App\Module\Block\UI\Mcp;

use App\Module\Block\Domain\Model\Block;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * get_block: a block's definition, to change with save_block.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class GetBlockTool implements McpTool
{
    public function __construct(
        private McpBlocks $mcp,
    ) {
    }

    public function name(): string
    {
        return 'get_block';
    }

    public function title(): string
    {
        return 'Get a block\'s definition';
    }

    public function description(): string
    {
        return 'Gives the YAML definition of a block of the workspace, which save_block takes back, and the regions it is in.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'block' => ['type' => 'string', 'description' => 'Its name, as list_blocks gives it.', 'maxLength' => Block::MAX_NAME_LENGTH],
            ],
            'required' => ['block'],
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
        $block = $this->mcp->block($arguments['block']);

        return ['name' => $block->name, 'definition' => $block->source, 'places' => $this->mcp->places($block->id)];
    }
}
