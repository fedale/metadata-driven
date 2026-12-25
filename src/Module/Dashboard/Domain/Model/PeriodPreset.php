<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Domain\Model;

/**
 * A period told by the day it is looked at. The weeks start on Monday, as those the records are
 * grouped by.
 */
enum PeriodPreset: string
{
    case Today = 'today';
    case ThisWeek = 'this_week';
    case LastWeek = 'last_week';
    case ThisMonth = 'this_month';
    case LastMonth = 'last_month';
    case ThisQuarter = 'this_quarter';
    case LastQuarter = 'last_quarter';
    case ThisYear = 'this_year';
    case LastYear = 'last_year';
    case Last7Days = 'last_7_days';
    case Last30Days = 'last_30_days';
    case Last12Months = 'last_12_months';
    case Next7Days = 'next_7_days';
    case Next30Days = 'next_30_days';

    /**
     * @param \DateTimeImmutable $today midnight, in the reader's zone
     *
     * @return array{\DateTimeImmutable, \DateTimeImmutable} its first day, and the first one after it
     */
    public function range(\DateTimeImmutable $today): array
    {
        $week = $today->modify('monday this week');
        $month = $today->modify('first day of this month');
        $quarter = $month->modify(\sprintf('-%d months', ((int) $month->format('n') - 1) % 3));
        $year = $today->setDate((int) $today->format('Y'), 1, 1);

        return match ($this) {
            self::Today => [$today, $today->modify('+1 day')],
            self::ThisWeek => [$week, $week->modify('+1 week')],
            self::LastWeek => [$week->modify('-1 week'), $week],
            self::ThisMonth => [$month, $month->modify('+1 month')],
            self::LastMonth => [$month->modify('-1 month'), $month],
            self::ThisQuarter => [$quarter, $quarter->modify('+3 months')],
            self::LastQuarter => [$quarter->modify('-3 months'), $quarter],
            self::ThisYear => [$year, $year->modify('+1 year')],
            self::LastYear => [$year->modify('-1 year'), $year],
            // Today is one of the days, before or after it.
            self::Last7Days => [$today->modify('-6 days'), $today->modify('+1 day')],
            self::Last30Days => [$today->modify('-29 days'), $today->modify('+1 day')],
            // Whole months, this one included.
            self::Last12Months => [$month->modify('-11 months'), $month->modify('+1 month')],
            self::Next7Days => [$today, $today->modify('+7 days')],
            self::Next30Days => [$today, $today->modify('+30 days')],
        };
    }
}
