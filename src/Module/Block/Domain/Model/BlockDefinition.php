<?php

declare(strict_types=1);

namespace App\Module\Block\Domain\Model;

/**
 * What a block's YAML says.
 */
final readonly class BlockDefinition
{
    /**
     * @param list<string>    $visibleTo roles and permissions, one of which is enough; empty: everyone
     * @param list<BlockItem> $items     a menu's
     * @param string          $text      a text's, in Markdown
     * @param string          $dashboard a tile's: the name of its dashboard
     * @param string          $tile      a tile's: its label, as the dashboard has it
     */
    public function __construct(
        public BlockType $type,
        public string $label,
        public array $visibleTo = [],
        public bool $folds = false,
        public array $items = [],
        public string $text = '',
        public string $dashboard = '',
        public string $tile = '',
    ) {
    }
}
