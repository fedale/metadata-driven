<?php

declare(strict_types=1);

namespace App\Module\Block\UI\Mcp;

use App\Module\Block\Application\BlockAdministration;
use App\Module\Block\Application\Blocks;
use App\Module\Block\Application\BlockTargets;
use App\Module\Block\Application\BlockUses;
use App\Module\Block\Application\WorkspaceBlocks;
use App\Module\Block\Contract\TargetKind;
use App\Shared\Mcp\McpTool;
use App\Shared\Message\MessageTranslator;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * list_blocks: the blocks there are, and where each one is.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class ListBlocksTool implements McpTool
{
    public function __construct(
        private McpBlocks $mcp,
        private BlockAdministration $administration,
        private WorkspaceBlocks $own,
        private Blocks $builtIn,
        private BlockUses $uses,
        private BlockTargets $targets,
        private MessageTranslator $messages,
    ) {
    }

    public function name(): string
    {
        return 'list_blocks';
    }

    public function title(): string
    {
        return 'List the blocks';
    }

    public function description(): string
    {
        return 'Lists the blocks around the pages: menus, texts and tiles of a dashboard the workspace made (own: true), and those of the application (records, manage, shortcuts). For each, places, the regions it is in (area every: all the pages), and used_by, the forms and the texts that place it with a {block:name} token; one with neither shows nowhere. pages are the names a menu may open under page. get_block gives the definition of one.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => new \stdClass(),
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
        $labels = $this->own->labels();
        $blocks = [];
        foreach ($this->administration->all() as $id => $block) {
            $blocks[] = [
                'name' => $block->name,
                'label' => $labels[$id] ?? $block->name,
                'own' => true,
                'type' => $this->own->definition($block)?->type->value,
            ] + $this->where($id, $block->name);
        }
        foreach ($this->builtIn->all() as $name => $provider) {
            $blocks[] = ['name' => $name, 'label' => $provider->info()->label, 'own' => false, 'type' => 'menu'] + $this->where($name, $name);
        }

        return ['blocks' => $blocks, 'pages' => array_keys($this->targets->names(TargetKind::Page))];
    }

    /**
     * @return array<string, mixed>
     */
    private function where(string $key, string $name): array
    {
        return ['places' => $this->mcp->places($key), 'used_by' => $this->messages->transAll($this->uses->of($name))];
    }
}
