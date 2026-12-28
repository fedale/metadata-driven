<?php

declare(strict_types=1);

namespace App\Module\Block\Application;

use App\Module\Block\Domain\Model\Block;
use App\Module\Block\Domain\Repository\BlockRepository;
use App\Module\Metadata\Contract\LayoutBlocksInterface;

/**
 * The blocks a {block:name} token may place, by the name it says: all there are.
 */
final readonly class PlaceableBlocks implements LayoutBlocksInterface
{
    public function __construct(
        private Blocks $builtIn,
        private BlockRepository $repository,
        private WorkspaceBlocks $own,
        private BlockMarkdown $markdown,
    ) {
    }

    public function placeable(): array
    {
        return $this->labels($this->repository->all());
    }

    /**
     * Those a text may place: not itself, nor one that places others.
     *
     * @return array<string, string> label by name, sorted on the label
     */
    public function inText(?string $name): array
    {
        return $this->labels(array_filter($this->repository->all(), fn (Block $block): bool => $name !== $block->name && [] === $this->markdown->placed($this->own->definition($block)->text ?? '')));
    }

    /**
     * @param array<string, Block> $own by id
     *
     * @return array<string, string>
     */
    private function labels(array $own): array
    {
        $labels = [];
        foreach ($this->own->labels() as $id => $label) {
            if (isset($own[$id])) {
                $labels[$own[$id]->name] = $label;
            }
        }
        foreach ($this->builtIn->all() as $name => $provider) {
            $labels[$name] = $provider->info()->label;
        }
        natcasesort($labels);

        return $labels;
    }
}
