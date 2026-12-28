<?php

declare(strict_types=1);

namespace App\Module\Block\Application;

use App\Module\Block\Domain\Exception\InvalidBlock;
use App\Module\Block\Domain\Model\Block;
use App\Module\Block\Domain\Repository\BlockRepository;
use App\Shared\Message\Message;
use App\Shared\Message\MessageList;
use Symfony\Component\Uid\Uuid;

/**
 * Writes the blocks of the workspace, checked against what they name. Whether the user may is their
 * caller's to check (admin.metadata).
 */
final readonly class BlockAdministration
{
    /** The pages at /admin/blocks/<name>. */
    private const array RESERVED_NAMES = ['new', 'layout', 'preview'];

    public function __construct(
        private BlockRepository $repository,
        private Blocks $builtIn,
        private BlockCheck $check,
        private BlockTranslations $translations,
        private Layouts $layouts,
        private BlockUses $uses,
    ) {
    }

    /**
     * @return array<string, Block> by id, in the order of their names
     */
    public function all(): array
    {
        return $this->repository->all();
    }

    public function find(string $name): ?Block
    {
        return array_find($this->repository->all(), static fn (Block $block): bool => $name === $block->name);
    }

    /** Whether a block, or a page here, has the name. */
    public function isTaken(string $name): bool
    {
        return \in_array($name, self::RESERVED_NAMES, true) || Layouts::PAGE === $name || isset($this->builtIn->all()[$name]) || null !== $this->find($name);
    }

    /**
     * Placed nowhere yet: the layout does.
     *
     * @throws InvalidBlock
     */
    public function create(string $name, string $source): Block
    {
        if (1 !== preg_match('/^'.Block::NAME.'$/D', $name) || \strlen($name) > Block::MAX_NAME_LENGTH) {
            throw new InvalidBlock([new Message('block.name', 'A name has lowercase letters, digits and underscores, starts with a letter and is at most %max% characters long.', ['max' => Block::MAX_NAME_LENGTH])], ofName: true);
        }
        if ($this->isTaken($name)) {
            throw new InvalidBlock([new Message('block.name_taken', 'There is already a block, or a page, named "%name%".', ['name' => $name])], ofName: true);
        }
        $this->check->verified($source);
        $block = new Block(Uuid::v7()->toRfc4122(), $name, $source);
        $this->repository->save($block);

        return $block;
    }

    /**
     * @throws InvalidBlock
     */
    public function update(Block $block, string $source): void
    {
        $this->check->verified($source, $block->name);
        $changed = $block->withSource($source);
        $this->translations->during($block, $changed, fn () => $this->repository->save($changed));
    }

    /**
     * Out of every region it is in, too. Not while a text or a form's layout places it: its token would
     * say nothing.
     *
     * @param list<string> $goingObjects objects about to be deleted with their views, which don't count
     *
     * @throws InvalidBlock
     */
    public function delete(Block $block, array $goingObjects = []): void
    {
        if (null !== $problem = $this->stillPlaced($block, $goingObjects)) {
            throw new InvalidBlock([$problem]);
        }
        $this->remove($block);
    }

    /**
     * Why the block can't be deleted, null when it can.
     *
     * @param list<string> $goingObjects objects about to be deleted, by name
     */
    public function stillPlaced(Block $block, array $goingObjects = []): ?Message
    {
        $uses = $this->uses->of($block->name, $goingObjects);

        return [] === $uses ? null : new Message('block.still_placed', '{block:%name%} is still placed by %uses%: remove the tokens first.', ['name' => $block->name, 'uses' => new MessageList($uses)]);
    }

    /** Deletes the block whatever places it: for a caller that asked stillPlaced(). */
    public function remove(Block $block): void
    {
        $this->translations->during($block, null, function () use ($block): void {
            $this->layouts->removeEverywhere($block->id);
            $this->repository->delete($block->id);
        });
    }
}
