<?php

declare(strict_types=1);

namespace App\Module\Block\Application;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Block\Contract\Dto\BlockInfo;
use App\Module\Block\Contract\Dto\Current;
use App\Module\Block\Contract\Dto\MenuItem;
use App\Module\Block\Contract\Dto\PageContext;
use App\Module\Block\Contract\TargetKind;
use App\Module\Block\Domain\Exception\InvalidBlock;
use App\Module\Block\Domain\Model\Block;
use App\Module\Block\Domain\Model\BlockDefinition;
use App\Module\Block\Domain\Model\BlockItem;
use App\Module\Block\Domain\Model\BlockType;
use App\Module\Block\Domain\Repository\BlockRepository;
use Psr\Log\LoggerInterface;

/**
 * The blocks the workspace made, as their readers meet them: in their language, with only the links
 * they may open. What "visible_to" says only ever hides: it opens nothing to anyone.
 */
final readonly class WorkspaceBlocks
{
    public function __construct(
        private BlockRepository $repository,
        private BlockTargets $targets,
        private BlockTexts $texts,
        private BlockMarkdown $markdown,
        private AccessCheckerInterface $access,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, string> the label of each, by id
     */
    public function labels(): array
    {
        return array_map(fn (Block $block): string => $this->localized($block)->label ?? $block->name, $this->repository->all());
    }

    /**
     * Null when there is none of that id, or nothing in it for whoever is signed in.
     */
    public function show(string $id, PageContext $page): MenuBlock|TextBlock|null
    {
        $block = $this->repository->all()[$id] ?? null;
        $definition = null === $block ? null : $this->localized($block);

        return null === $block || null === $definition ? null : $this->shown($block->name, $definition, $page);
    }

    /**
     * One being written, as whoever is signed in would meet it: its texts as they are written, open
     * even when it folds. Null when there is nothing in it for them.
     */
    public function preview(BlockDefinition $definition): MenuBlock|TextBlock|null
    {
        $block = $this->shown('preview', $definition, new PageContext(''));

        return $block instanceof MenuBlock ? new MenuBlock($block->info, $block->items, true) : $block;
    }

    private function shown(string $name, BlockDefinition $definition, PageContext $page): MenuBlock|TextBlock|null
    {
        if (!$this->mayBeShown($definition->visibleTo)) {
            return null;
        }
        $info = new BlockInfo($name, $definition->label, $definition->folds, titled: true);
        if (BlockType::Text === $definition->type) {
            return new TextBlock($info, $this->markdown->toHtml($definition->text));
        }
        $items = $this->items($definition, $page);

        return [] === $items ? null : new MenuBlock($info, $items, array_any($items, static fn (MenuItem $item): bool => Current::No !== $item->current));
    }

    /**
     * What a saved block's source says. It was checked then; null for one written by hand, or by a
     * version of the application that knows more: no page fails because of a block.
     */
    public function definition(Block $block): ?BlockDefinition
    {
        try {
            return BlockYaml::definition($block->source);
        } catch (InvalidBlock $e) {
            $this->logger->warning('The block "{block}" can\'t be read: {error}', ['block' => $block->name, 'error' => $e->getMessage()]);

            return null;
        }
    }

    private function localized(Block $block): ?BlockDefinition
    {
        $definition = $this->definition($block);

        return null === $definition ? null : $this->texts->localized($block->name, $definition);
    }

    /**
     * @return list<MenuItem>
     */
    private function items(BlockDefinition $definition, PageContext $page): array
    {
        $shown = array_values(array_filter($definition->items, fn (BlockItem $item): bool => $this->mayBeShown($item->visibleTo)));
        $names = [];
        foreach ($shown as $item) {
            $names[$item->kind->value][] = $item->target;
        }
        $links = [];
        foreach ($names as $kind => $targets) {
            $links[$kind] = TargetKind::Url->value === $kind ? [] : $this->targets->links(TargetKind::from($kind), $targets, $page);
        }

        $items = [];
        foreach ($shown as $item) {
            if (TargetKind::Url === $item->kind) {
                $items[] = new MenuItem($item->label ?? $item->target, url: $item->target);
            } elseif (null !== $link = $links[$item->kind->value][$item->target] ?? null) {
                $items[] = $link->shownAs($item->label ?? $link->label);
            }
        }

        return $items;
    }

    /**
     * @param list<string> $visibleTo
     */
    private function mayBeShown(array $visibleTo): bool
    {
        return [] === $visibleTo || array_any($visibleTo, $this->access->holds(...));
    }
}
