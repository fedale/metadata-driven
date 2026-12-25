<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Package\UI;

use App\Module\Package\UI\LongRequest;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class LongRequestTest extends TestCase
{
    private string $memory;
    private string $time;

    protected function setUp(): void
    {
        $this->memory = (string) \ini_get('memory_limit');
        $this->time = (string) \ini_get('max_execution_time');
    }

    protected function tearDown(): void
    {
        ini_set('memory_limit', $this->memory);
        set_time_limit((int) $this->time);
    }

    public function testRaisesTheLimitsAndLiftsTheSessionsLockThenPutsTheLimitsBack(): void
    {
        ini_set('memory_limit', '400M');
        set_time_limit(300);
        $session = new Session(new MockArraySessionStorage());
        $session->start();
        $request = new Request();
        $request->setSession($session);

        $during = LongRequest::run($request, static fn (): array => [\ini_get('memory_limit'), \ini_get('max_execution_time'), $session->isStarted()]);

        self::assertSame(['512M', '1800', false], $during);
        self::assertSame(['400M', '300'], [\ini_get('memory_limit'), \ini_get('max_execution_time')]);
    }

    public function testNeverLowersTheMemoryLimitAndPutsTheTimeBackAfterAnError(): void
    {
        ini_set('memory_limit', '2G');
        set_time_limit(300);
        $during = null;
        try {
            LongRequest::run(new Request(), static function () use (&$during): never {
                $during = \ini_get('memory_limit');
                throw new \RuntimeException('refused');
            });
        } catch (\RuntimeException) {
        }

        self::assertSame('2G', $during);
        self::assertSame(['2G', '300'], [\ini_get('memory_limit'), \ini_get('max_execution_time')]);
    }
}
