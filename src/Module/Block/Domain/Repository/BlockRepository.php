<?php

declare(strict_types=1);

namespace App\Module\Block\Domain\Repository;

use App\Module\Block\Domain\Model\Block;

/**
 * The blocks the current workspace made.
 */
interface BlockRepository
{
    /**
     * @return array<string, Block> by id, in the order of their names
     */
    public function all(): array;

    public function save(Block $block): void;

    public function delete(string $id): void;
}
