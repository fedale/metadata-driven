<?php

declare(strict_types=1);

namespace App\Module\Block\Application;

use App\Module\Block\Domain\Model\Block;
use App\Module\Block\Domain\Repository\BlockRepository;
use App\Module\Metadata\Contract\Dto\ViewDefinitionDto;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Shared\Message\Message;

/**
 * Where the {block:name} tokens place a block: in the layouts of the forms and of the form views, and in
 * the texts of other blocks. The regions are the layout's (Layouts::placesOf()).
 */
final readonly class BlockUses
{
    public function __construct(
        private MetadataRegistryInterface $metadata,
        private BlockRepository $repository,
        private WorkspaceBlocks $blocks,
        private BlockMarkdown $markdown,
    ) {
    }

    /**
     * @param list<string> $exceptObjects those whose views don't count
     *
     * @return list<Message>
     */
    public function of(string $name, array $exceptObjects = []): array
    {
        $uses = [];
        foreach (array_diff_key($this->metadata->allObjects(), array_flip($exceptObjects)) as $object) {
            foreach ($object->views as $view) {
                if (ViewKind::Form === $view->kind && \in_array($name, ViewDefinitionDto::blockTokens($view->source), true)) {
                    $uses[] = new Message('block.in_view', 'form view %object%/%view%', ['object' => $object->name, 'view' => $view->name]);
                }
            }
        }
        foreach ($this->metadata->allForms() as $form) {
            if (\in_array($name, ViewDefinitionDto::blockTokens($form->root->layout ?? ''), true)) {
                $uses[] = new Message('block.in_form', 'form %form%', ['form' => $form->name]);
            }
        }

        return [...$uses, ...$this->inTexts($name)];
    }

    /**
     * @return list<Message> the other blocks whose text places it
     */
    public function inTexts(string $name): array
    {
        $placing = array_filter($this->repository->all(), fn (Block $block): bool => $name !== $block->name && \in_array($name, $this->markdown->placed($this->blocks->definition($block)->text ?? ''), true));

        return array_values(array_map(static fn (Block $block): Message => new Message('block.in_block', 'block %block%', ['block' => $block->name]), $placing));
    }
}
