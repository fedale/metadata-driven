<?php

declare(strict_types=1);

namespace App\Module\Block\UI\Mcp;

use App\Module\Block\Application\BlockAdministration;
use App\Module\Block\Domain\Model\Block;
use App\Shared\Mcp\McpTool;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * delete_block: a block deleted, out of every region.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class DeleteBlockTool implements McpTool
{
    public function __construct(
        private McpBlocks $mcp,
        private BlockAdministration $administration,
    ) {
    }

    public function name(): string
    {
        return 'delete_block';
    }

    public function title(): string
    {
        return 'Delete a block';
    }

    public function description(): string
    {
        return 'Deletes a block of the workspace, with the translations of its texts, and takes it out of every region; what it opened stays. Refused while a form or a text places it with a {block:name} token: take the token out first. Cannot be undone: keep its definition (get_block) first if it may come back.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'block' => ['type' => 'string', 'description' => 'Its name.', 'maxLength' => Block::MAX_NAME_LENGTH],
            ],
            'required' => ['block'],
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
        $block = $this->mcp->block($arguments['block']);
        $this->mcp->checked(fn () => $this->administration->delete($block));

        return ['deleted' => $block->name];
    }
}
