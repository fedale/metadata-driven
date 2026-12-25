<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Debug;

use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bridge\Doctrine\Middleware\Debug\Query;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Keeps the first queries of a request for the profiler, and drops the others. In debug, every
 * query is kept with its parameters and its backtrace until the request ends: writing the
 * thousands of records of a package that way takes gigabytes. The service decorated exists in
 * debug only.
 */
#[AsDecorator('doctrine.debug_data_holder', onInvalid: ContainerInterface::IGNORE_ON_INVALID_REFERENCE)]
final class BoundedDebugDataHolder extends DebugDataHolder implements ResetInterface
{
    /** Far more than a page should run: what a page's profile is read for is not lost. */
    public const int MAX_QUERIES = 1000;

    private int $kept = 0;

    public function __construct(
        private readonly DebugDataHolder $inner,
    ) {
    }

    public function addQuery(string $connectionName, Query $query): void
    {
        if ($this->kept >= self::MAX_QUERIES) {
            return;
        }
        ++$this->kept;
        $this->inner->addQuery($connectionName, $query);
    }

    /**
     * @return array<mixed>
     */
    public function getData(): array
    {
        return $this->inner->getData();
    }

    public function reset(): void
    {
        $this->kept = 0;
        $this->inner->reset();
    }
}
