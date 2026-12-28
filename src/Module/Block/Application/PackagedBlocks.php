<?php

declare(strict_types=1);

namespace App\Module\Block\Application;

use App\Module\Block\Contract\Dto\BlockSource;
use App\Module\Block\Contract\Exception\InvalidBlockSource;
use App\Module\Block\Contract\PackagedBlocksInterface;
use App\Module\Block\Domain\Exception\InvalidBlock;
use App\Module\Block\Domain\Model\Block;
use App\Module\Metadata\Contract\Dto\ViewDefinitionDto;
use Symfony\Component\Yaml\Exception\ParseException;

/**
 * The blocks as the packages handle them: through BlockAdministration, as the admin's pages.
 */
final readonly class PackagedBlocks implements PackagedBlocksInterface
{
    public function __construct(
        private BlockAdministration $administration,
        private Blocks $builtIn,
    ) {
    }

    public function all(): array
    {
        return array_map(static fn (Block $block): BlockSource => new BlockSource($block->id, $block->name, self::data($block)), $this->administration->all());
    }

    public function isTaken(string $name): bool
    {
        return $this->administration->isTaken($name);
    }

    public function isBuiltIn(string $name): bool
    {
        return isset($this->builtIn->all()[$name]);
    }

    public function reserve(string $name): string
    {
        try {
            return $this->administration->create($name, BlockYaml::dump(['type' => 'text', 'label' => $name, 'text' => $name]))->id;
        } catch (InvalidBlock $e) {
            throw new InvalidBlockSource($e->problems);
        }
    }

    public function save(string $id, array $definition): void
    {
        try {
            $this->administration->update($this->administration->all()[$id] ?? throw new \InvalidArgumentException(\sprintf('There is no block %s.', $id)), BlockYaml::dump($definition));
        } catch (InvalidBlock $e) {
            throw new InvalidBlockSource($e->problems);
        }
    }

    public function delete(array $ids, array $goingObjects = []): array
    {
        $blocks = array_values(array_intersect_key($this->administration->all(), array_flip($ids)));
        // Those that place others first: one among them may be going too.
        usort($blocks, static fn (Block $a, Block $b): int => \count(ViewDefinitionDto::blockTokens($b->source)) <=> \count(ViewDefinitionDto::blockTokens($a->source)));
        $problems = [];
        foreach ($blocks as $block) {
            if (null !== $problem = $this->administration->stillPlaced($block, $goingObjects)) {
                $problems[] = $problem;
            }
            // Gone all the same, for the caller to find what else prevents its operation.
            $this->administration->remove($block);
        }

        return $problems;
    }

    /**
     * @return array<string, mixed>
     */
    private static function data(Block $block): array
    {
        try {
            $data = BlockYaml::parse($block->source);
        } catch (ParseException) {
            $data = null;
        }
        // A source this version of the app no longer reads: as it is, which no package's equals.
        $data = \is_array($data) ? $data : ['source' => $block->source];

        return array_combine(array_map(strval(...), array_keys($data)), array_values($data));
    }
}
