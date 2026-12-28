<?php

declare(strict_types=1);

namespace App\Module\Block\Application;

use App\Module\Block\Contract\Dto\BlockInfo;

/**
 * A text of the workspace, as its reader sees it.
 */
final readonly class TextBlock
{
    public function __construct(
        public BlockInfo $info,
        /** Made by BlockMarkdown: no HTML of whoever wrote it. */
        public string $html,
    ) {
    }
}
