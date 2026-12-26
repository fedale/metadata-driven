<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Package\UI;

use App\Module\Package\UI\InstallTime;
use PHPUnit\Framework\TestCase;

final class InstallTimeTest extends TestCase
{
    public function testAFewSecondsUntilThereAreRecordsToWrite(): void
    {
        self::assertSame(InstallTime::SECONDS, InstallTime::of(0)->unit);
        self::assertSame(InstallTime::SECONDS, InstallTime::of(500)->unit);
    }

    public function testThenMinutesRoundedUp(): void
    {
        self::assertSame(InstallTime::MINUTES, InstallTime::of(5_000)->unit);
        self::assertGreaterThanOrEqual(1, InstallTime::of(5_000)->count);
        self::assertGreaterThan(InstallTime::of(20_000)->count, InstallTime::of(100_000)->count);
    }
}
