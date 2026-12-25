<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Debug;

use App\Shared\Infrastructure\Debug\BoundedDebugDataHolder;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bridge\Doctrine\Middleware\Debug\Query;

final class BoundedDebugDataHolderTest extends TestCase
{
    public function testKeepsTheFirstQueriesOnlyUntilReset(): void
    {
        $holder = new BoundedDebugDataHolder(new DebugDataHolder());
        for ($i = 0; $i < BoundedDebugDataHolder::MAX_QUERIES + 5; ++$i) {
            $holder->addQuery('default', self::query('SELECT '.$i));
        }

        $queries = $holder->getData()['default'];
        self::assertIsArray($queries);
        self::assertCount(BoundedDebugDataHolder::MAX_QUERIES, $queries);
        self::assertSame('SELECT 0', array_column($queries, 'sql')[0] ?? null);

        $holder->reset();
        self::assertSame([], $holder->getData());
        $holder->addQuery('default', self::query('SELECT 1'));
        self::assertCount(1, (array) $holder->getData()['default']);
    }

    private static function query(string $sql): Query
    {
        $query = new Query($sql);
        $query->start();
        $query->stop();

        return $query;
    }
}
