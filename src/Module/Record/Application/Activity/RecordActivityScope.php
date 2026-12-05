<?php

declare(strict_types=1);

namespace App\Module\Record\Application\Activity;

use App\Module\Record\Contract\Dto\RecordActivitySource;
use App\Module\Record\Contract\RecordActivityScopeInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * A stack of sources: within() for an operation, push() and pop() for a command, which has no
 * callable to wrap (RecordActivityOfCommands). A source naming no actor takes the outer one's:
 * the records a workflow's delete cascades to are still for whoever triggered it.
 */
final class RecordActivityScope implements RecordActivityScopeInterface, ResetInterface
{
    /** @var list<RecordActivitySource> */
    private array $sources = [];

    public function within(RecordActivitySource $source, callable $operation): mixed
    {
        $depth = $this->push($source);
        try {
            return $operation();
        } finally {
            $this->pop($depth);
        }
    }

    /**
     * @return int the depth to pop() back to
     */
    public function push(RecordActivitySource $source): int
    {
        $depth = \count($this->sources);
        $outer = $this->current();
        $this->sources[] = null === $source->actor && null !== $outer?->actor
            ? new RecordActivitySource($source->path, $source->ref, $source->label, $outer->actor)
            : $source;

        return $depth;
    }

    public function pop(int $depth): void
    {
        $this->sources = \array_slice($this->sources, 0, $depth);
    }

    public function current(): ?RecordActivitySource
    {
        return $this->sources[array_key_last($this->sources) ?? -1] ?? null;
    }

    public function reset(): void
    {
        $this->sources = [];
    }
}
