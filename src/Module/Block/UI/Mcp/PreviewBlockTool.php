<?php

declare(strict_types=1);

namespace App\Module\Block\UI\Mcp;

use App\Module\Access\Contract\ActingRoleInterface;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Block\Application\BlockCheck;
use App\Module\Block\Application\MenuBlock;
use App\Module\Block\Application\TextBlock;
use App\Module\Block\Application\TileBlock;
use App\Module\Block\Application\WorkspaceBlocks;
use App\Module\Block\Domain\Model\Block;
use App\Module\Block\Domain\Model\BlockDefinition;
use App\Shared\Mcp\McpTool;
use App\Shared\Mcp\McpToolFailed;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * preview_block: what a definition would show, or what is wrong with it; nothing is saved.
 */
#[AutoconfigureTag(McpTool::TAG)]
final readonly class PreviewBlockTool implements McpTool
{
    public function __construct(
        private McpBlocks $mcp,
        private BlockCheck $check,
        private WorkspaceBlocks $blocks,
        private WorkspaceRolesInterface $roles,
        private ActingRoleInterface $actingRole,
    ) {
    }

    public function name(): string
    {
        return 'preview_block';
    }

    public function title(): string
    {
        return 'Preview a block';
    }

    public function description(): string
    {
        return 'Checks a block\'s YAML definition and gives what it would show, without saving it: the links of a menu, the parts of a text, the title of a tile (read_dashboard gives its figures); or everything wrong with it, each by its place (items.2.label is the label of the second item). As you would meet it or, with role, as a member of that role alone would: shown is false when there is nothing in it for them. Give block when it is one that exists. Do it before save_block, and tell the person what the block would hold.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'definition' => ['type' => 'string', 'description' => 'Its YAML definition.', 'maxLength' => McpBlocks::MAX_DEFINITION],
                'block' => ['type' => 'string', 'description' => 'The name of the block it would replace the definition of.', 'maxLength' => Block::MAX_NAME_LENGTH],
                'role' => ['type' => 'string', 'description' => 'See it as a member of this role, ROLE_SALES.', 'maxLength' => 255],
            ],
            'required' => ['definition'],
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
        $name = isset($arguments['block']) ? $this->mcp->block($arguments['block'])->name : null;
        $role = \is_string($arguments['role'] ?? null) ? $arguments['role'] : null;
        if (null !== $role && !\array_key_exists($role, $this->roles->roles())) {
            throw new McpToolFailed(\sprintf('No role "%s" of the members: they are %s.', $role, implode(', ', array_keys($this->roles->roles()))));
        }
        $definition = $this->mcp->checked(fn (): BlockDefinition => $this->check->verified(\is_string($arguments['definition']) ? $arguments['definition'] : '', $name));
        $show = fn (): MenuBlock|TextBlock|TileBlock|null => $this->blocks->preview($definition);
        $block = null === $role ? $show() : $this->actingRole->actAs($role, $show);

        return null === $block ? ['shown' => false] : ['shown' => true] + $this->mcp->shown($block);
    }
}
