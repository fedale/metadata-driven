<?php

declare(strict_types=1);

namespace App\Module\Block\Application;

use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Block\Contract\BlockTilesInterface;
use App\Module\Block\Contract\TargetKind;
use App\Module\Block\Domain\Exception\InvalidBlock;
use App\Module\Block\Domain\Model\Block;
use App\Module\Block\Domain\Model\BlockDefinition;
use App\Module\Block\Domain\Model\BlockType;
use App\Module\Block\Domain\Repository\BlockRepository;
use App\Module\Metadata\Contract\Dto\ViewDefinitionDto;
use App\Shared\Message\Message;
use App\Shared\Message\MessageList;

/**
 * Whether a source is a block that can be saved: its YAML, then what it names, against the pages
 * there are, the tiles, the other blocks, and the roles and permissions of the workspace.
 */
final readonly class BlockCheck
{
    public function __construct(
        private BlockTargets $targets,
        private WorkspaceRolesInterface $roles,
        private BlockTilesInterface $tiles,
        private Blocks $builtIn,
        private BlockRepository $repository,
        private WorkspaceBlocks $blocks,
        private BlockMarkdown $markdown,
        private BlockUses $uses,
    ) {
    }

    /**
     * What the source says, once it is one that could be saved.
     *
     * @param string|null $name the block's; null for one not saved yet
     *
     * @throws InvalidBlock
     */
    public function verified(string $source, ?string $name = null): BlockDefinition
    {
        $definition = BlockYaml::definition($source);
        $holdable = $this->roles->roles() + $this->roles->permissions();
        $problems = self::unknown($definition->visibleTo, $holdable, 'visible_to');
        $names = [];
        foreach ($definition->items as $i => $item) {
            $at = 'items.'.($i + 1);
            $problems = [...$problems, ...self::unknown($item->visibleTo, $holdable, $at.'.visible_to')];
            if (TargetKind::Url === $item->kind) {
                continue;
            }
            $names[$item->kind->value] ??= $this->targets->names($item->kind);
            if (!isset($names[$item->kind->value][$item->target])) {
                $problems[] = new Message('block.unknown_target', '%at%: there is no "%name%" to open.', ['at' => $at.'.'.$item->kind->value, 'name' => $item->target]);
            }
        }
        if (BlockType::Tile === $definition->type) {
            $dashboard = $this->tiles->all()[$definition->dashboard] ?? null;
            if (null === $dashboard) {
                $problems[] = new Message('block.unknown_dashboard', 'dashboard: there is no dashboard "%name%".', ['name' => $definition->dashboard]);
            } elseif (!\in_array($definition->tile, $dashboard['tiles'], true)) {
                $problems[] = new Message('block.unknown_tile', 'tile: the dashboard "%dashboard%" has no tile "%name%"; it has %tiles%.', ['dashboard' => $definition->dashboard, 'name' => $definition->tile, 'tiles' => implode(', ', array_map(static fn (string $tile): string => '"'.$tile.'"', $dashboard['tiles']))]);
            }
        }
        $problems = [...$problems, ...$this->placed($definition->text, $name)];
        if ([] !== $problems) {
            throw new InvalidBlock($problems);
        }

        return $definition;
    }

    /**
     * The blocks a text places: a block in its place, one that is there, and none that places others,
     * for there to be no circle.
     *
     * @return list<Message>
     */
    private function placed(string $text, ?string $name): array
    {
        $tokens = ViewDefinitionDto::blockTokens($text);
        if ([] === $tokens) {
            return [];
        }
        $problems = [];
        if (\count($this->markdown->placed($text)) !== \count($tokens)) {
            $problems[] = new Message('block.token_alone', 'text: a {block:name} goes on a line of its own, with an empty line before and after.');
        }
        foreach (array_unique($tokens) as $token) {
            $own = array_find($this->repository->all(), static fn (Block $block): bool => $token === $block->name);
            if (null === $own && !isset($this->builtIn->all()[$token])) {
                $problems[] = new Message('block.unknown_block', 'text: there is no block "%name%" to place.', ['name' => $token]);
            } elseif ($token === $name || (null !== $own && [] !== $this->markdown->placed($this->blocks->definition($own)->text ?? ''))) {
                $problems[] = new Message('block.nested', 'text: "%name%" places other blocks, so it can\'t be placed in a block.', ['name' => $token]);
            }
        }
        if (null !== $name && [] !== $uses = $this->uses->inTexts($name)) {
            $problems[] = new Message('block.placed_in_text', 'text: this block is placed in a text (%uses%), so it can\'t place others.', ['uses' => new MessageList($uses)]);
        }

        return $problems;
    }

    /**
     * @param list<string>               $names
     * @param array<string, string|null> $holdable by name
     *
     * @return list<Message>
     */
    private static function unknown(array $names, array $holdable, string $at): array
    {
        return array_map(
            static fn (string $name): Message => new Message('block.unknown_role', '%at%: there is no role or permission "%name%" for the members of the workspace.', ['at' => $at, 'name' => $name]),
            array_values(array_filter($names, static fn (string $name): bool => !\array_key_exists($name, $holdable))),
        );
    }
}
