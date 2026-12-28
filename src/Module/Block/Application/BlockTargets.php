<?php

declare(strict_types=1);

namespace App\Module\Block\Application;

use App\Module\Block\Contract\BlockTargetsInterface;
use App\Module\Block\Contract\Dto\MenuItem;
use App\Module\Block\Contract\Dto\PageContext;
use App\Module\Block\Contract\TargetKind;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * What the items of a workspace's menu may open, from every module that has some.
 */
final readonly class BlockTargets
{
    /**
     * @param iterable<BlockTargetsInterface> $modules
     */
    public function __construct(
        #[AutowireIterator('app.block_targets')]
        private iterable $modules,
    ) {
    }

    /**
     * @return array<string, string> name => label, sorted on the name
     */
    public function names(TargetKind $kind): array
    {
        $names = [];
        foreach ($this->modules as $module) {
            $names += $module->names($kind);
        }
        ksort($names);

        return $names;
    }

    /**
     * @param list<string> $names
     *
     * @return array<string, MenuItem> by name, those the reader may open
     */
    public function links(TargetKind $kind, array $names, PageContext $page): array
    {
        $links = [];
        foreach ($this->modules as $module) {
            $links += $module->links($kind, $names, $page);
        }

        return $links;
    }
}
