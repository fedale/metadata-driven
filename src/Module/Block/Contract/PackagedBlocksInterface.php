<?php

declare(strict_types=1);

namespace App\Module\Block\Contract;

use App\Module\Block\Contract\Dto\BlockSource;
use App\Module\Block\Contract\Exception\InvalidBlockSource;
use App\Shared\Message\Message;

/**
 * The blocks the workspace made, for the packages that bring them. Where they are placed is the
 * workspace's: nothing here places one.
 */
interface PackagedBlocksInterface
{
    /**
     * @return array<string, BlockSource> by id
     */
    public function all(): array;

    /** Whether a new block can't have the name: another has it, or a page of the editor. */
    public function isTaken(string $name): bool;

    /** Whether the application itself has a block of the name, in every workspace. */
    public function isBuiltIn(string $name): bool;

    /**
     * Creates a block with nothing in it yet, for the layouts that place it to be saved before what it
     * opens exists; save() gives it its definition.
     *
     * @return string its id
     *
     * @throws InvalidBlockSource
     */
    public function reserve(string $name): string;

    /**
     * @param array<string, mixed> $definition
     *
     * @throws InvalidBlockSource
     */
    public function save(string $id, array $definition): void;

    /**
     * Deletes them, and tells which are still placed by something that stays; the layouts of the views of
     * $goingObjects don't. With a problem, the caller must roll its transaction back.
     *
     * @param list<string> $ids
     * @param list<string> $goingObjects objects about to be deleted, by name
     *
     * @return list<Message> what still places one of them
     */
    public function delete(array $ids, array $goingObjects = []): array;
}
