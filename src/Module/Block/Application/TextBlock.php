<?php

declare(strict_types=1);

namespace App\Module\Block\Application;

use App\Module\Block\Contract\Dto\BlockInfo;

/**
 * A text of the workspace, as its reader sees it.
 */
final readonly class TextBlock
{
    /**
     * @param list<string|MenuBlock|TextBlock|TileBlock> $parts in their order: HTML made by BlockMarkdown,
     *                                                          with none of whoever wrote it, and the blocks
     *                                                          the text places
     */
    public function __construct(
        public BlockInfo $info,
        public array $parts,
    ) {
    }

    public function hasTile(): bool
    {
        return array_any($this->parts, static fn (string|MenuBlock|self|TileBlock $part): bool => $part instanceof TileBlock || ($part instanceof self && $part->hasTile()));
    }
}
