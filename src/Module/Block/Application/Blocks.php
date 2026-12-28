<?php

declare(strict_types=1);

namespace App\Module\Block\Application;

use App\Module\Block\Contract\BlockProviderInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The blocks there are, wherever they are placed, if they are.
 */
final readonly class Blocks
{
    /**
     * @param iterable<BlockProviderInterface> $providers
     */
    public function __construct(
        #[AutowireIterator('app.block')]
        private iterable $providers,
    ) {
    }

    /**
     * @return array<string, BlockProviderInterface> by name
     */
    public function all(): array
    {
        $blocks = [];
        foreach ($this->providers as $provider) {
            $blocks[$provider->info()->name] = $provider;
        }

        return $blocks;
    }
}
