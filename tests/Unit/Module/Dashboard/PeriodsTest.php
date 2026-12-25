<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Dashboard;

use App\Module\Dashboard\Domain\Model\PeriodKey;
use App\Module\Dashboard\Domain\Model\PeriodPreset;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PeriodsTest extends TestCase
{
    #[TestWith([PeriodPreset::Today, '2026-03-31', '2026-04-01'])]
    #[TestWith([PeriodPreset::ThisWeek, '2026-03-30', '2026-04-06'])]
    #[TestWith([PeriodPreset::LastWeek, '2026-03-23', '2026-03-30'])]
    #[TestWith([PeriodPreset::ThisMonth, '2026-03-01', '2026-04-01'])]
    #[TestWith([PeriodPreset::LastMonth, '2026-02-01', '2026-03-01'])]
    #[TestWith([PeriodPreset::ThisQuarter, '2026-01-01', '2026-04-01'])]
    #[TestWith([PeriodPreset::LastQuarter, '2025-10-01', '2026-01-01'])]
    #[TestWith([PeriodPreset::ThisYear, '2026-01-01', '2027-01-01'])]
    #[TestWith([PeriodPreset::LastYear, '2025-01-01', '2026-01-01'])]
    #[TestWith([PeriodPreset::Last7Days, '2026-03-25', '2026-04-01'])]
    #[TestWith([PeriodPreset::Next7Days, '2026-03-31', '2026-04-07'])]
    #[TestWith([PeriodPreset::Next30Days, '2026-03-31', '2026-04-30'])]
    #[TestWith([PeriodPreset::Last30Days, '2026-03-02', '2026-04-01'])]
    #[TestWith([PeriodPreset::Last12Months, '2025-04-01', '2026-04-01'])]
    public function testAPresetIsToldByTheDay(PeriodPreset $preset, string $from, string $until): void
    {
        $range = $preset->range(new \DateTimeImmutable('2026-03-31 00:00', new \DateTimeZone('Europe/Rome')));
        // At midnight in the zone, the change of hour of 29 March included.
        self::assertSame([$from.' 00:00 Europe/Rome', $until.' 00:00 Europe/Rome'], array_map(static fn (\DateTimeImmutable $day): string => $day->format('Y-m-d H:i e'), $range));
    }

    #[TestWith(['day', '2026-02-28', '2026-02-28', '2026-03-01'])]
    #[TestWith(['week', '2026-W01', '2025-12-29', '2026-01-05'])]
    #[TestWith(['month', '2025-12', '2025-12-01', '2026-01-01'])]
    #[TestWith(['quarter', '2026-Q4', '2026-10-01', '2027-01-01'])]
    #[TestWith(['year', '2026', '2026-01-01', '2027-01-01'])]
    public function testAKeyIsItsDays(string $period, string $key, string $from, string $until): void
    {
        $range = PeriodKey::range($period, $key, new \DateTimeZone('Europe/Rome'));
        self::assertNotNull($range);
        self::assertSame([$from.' 00:00', $until.' 00:00'], array_map(static fn (\DateTimeImmutable $day): string => $day->format('Y-m-d H:i'), $range));
        self::assertSame($key, PeriodKey::of($period, $range[0]));
    }

    #[TestWith(['day', '2026-02-30'])]
    #[TestWith(['week', '2026-W60'])]
    #[TestWith(['month', '2026-13'])]
    #[TestWith(['quarter', '2026-Q5'])]
    #[TestWith(['year', '26'])]
    #[TestWith(['month', "2026-01\n"])]
    #[TestWith(['century', '20'])]
    public function testWhatIsNoKeyHasNoDays(string $period, string $key): void
    {
        self::assertNull(PeriodKey::range($period, $key, new \DateTimeZone('UTC')));
    }

    public function testGoesBackOverThePeriods(): void
    {
        self::assertSame(['2026-W02', '2026-W01', '2025-W52'], PeriodKey::back('week', '2025-W52', '2026-W02', 10));
        self::assertSame(['2026-Q1', '2025-Q4'], PeriodKey::back('quarter', '2020-Q1', '2026-Q1', 2));
        self::assertSame(['2026-03'], PeriodKey::back('month', '2026-03', '2026-03', 5));
        self::assertSame([], PeriodKey::back('month', '2026-04', '2026-03', 5));
    }
}
