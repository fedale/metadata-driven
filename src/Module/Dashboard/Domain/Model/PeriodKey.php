<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Domain\Model;

/**
 * One of the periods records are grouped by, as the group writes it: 2026-03-12, 2026-W12, 2026-03,
 * 2026-Q1, 2026. The keys of a period sort as they follow each other.
 */
final class PeriodKey
{
    private const array PATTERNS = [
        'day' => '/^(\d{4})-(\d\d)-(\d\d)$/D',
        'week' => '/^(\d{4})-W(\d\d)$/D',
        'month' => '/^(\d{4})-(\d\d)$/D',
        'quarter' => '/^(\d{4})-Q([1-4])$/D',
        'year' => '/^(\d{4})$/D',
    ];

    /**
     * The first day of the period and the first one after it, at midnight in the zone; null for
     * what is no key of it.
     *
     * @return array{\DateTimeImmutable, \DateTimeImmutable}|null
     */
    public static function range(string $period, string $key, \DateTimeZone $zone): ?array
    {
        if (!isset(self::PATTERNS[$period]) || 1 !== preg_match(self::PATTERNS[$period], $key, $parts)) {
            return null;
        }
        [$year, $second, $third] = [(int) $parts[1], (int) ($parts[2] ?? 1), (int) ($parts[3] ?? 1)];
        $day = new \DateTimeImmutable('today', $zone);
        $start = match ($period) {
            'week' => $day->setISODate($year, $second),
            'quarter' => $day->setDate($year, 3 * $second - 2, 1),
            default => $day->setDate($year, $second, $third),
        };

        // "2026-13" and "2026-W60" would be a period of the year after.
        return self::of($period, $start) === $key ? [$start, $start->modify('quarter' === $period ? '+3 months' : '+1 '.$period)] : null;
    }

    /**
     * The key of the period a day is in.
     */
    public static function of(string $period, \DateTimeImmutable $day): string
    {
        return match ($period) {
            'week' => $day->format('o-\WW'),
            'month' => $day->format('Y-m'),
            'quarter' => $day->format('Y-\Q').intdiv((int) $day->format('n') + 2, 3),
            'year' => $day->format('Y'),
            default => $day->format('Y-m-d'),
        };
    }

    /**
     * The keys from $first to $last, both included, but no more than the last $limit; none when one
     * of them is no key.
     *
     * @return list<string> the latest first
     */
    public static function back(string $period, string $first, string $last, int $limit): array
    {
        $utc = new \DateTimeZone('UTC');
        $keys = [];
        for ($key = $last; $key >= $first && \count($keys) < $limit; $key = self::of($period, $range[0]->modify('-1 day'))) {
            $range = self::range($period, $key, $utc);
            if (null === $range) {
                break;
            }
            $keys[] = $key;
        }

        return $keys;
    }
}
