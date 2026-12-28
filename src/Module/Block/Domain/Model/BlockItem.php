<?php

declare(strict_types=1);

namespace App\Module\Block\Domain\Model;

use App\Module\Block\Contract\TargetKind;

/**
 * An item of a workspace's menu.
 */
final readonly class BlockItem
{
    /**
     * @param string       $target    the name of what it opens, or the address
     * @param string|null  $label     null: the target's own
     * @param list<string> $visibleTo roles and permissions, one of which is enough; empty: everyone
     */
    public function __construct(
        public TargetKind $kind,
        public string $target,
        public ?string $label = null,
        public array $visibleTo = [],
    ) {
    }
}
