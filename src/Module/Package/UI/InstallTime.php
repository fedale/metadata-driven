<?php

declare(strict_types=1);

namespace App\Module\Package\UI;

/**
 * About how long a package takes to install, from its records: each is written, and next to them
 * the rest takes no time. A trial before it writes them too, and takes as long again.
 */
final readonly class InstallTime
{
    public const string SECONDS = 'seconds';
    public const string MINUTES = 'minutes';

    /**
     * Measured on 2026-12-26 on a developer's machine: 320 for fedale/geo-italy (8,023 records),
     * 160 for fedale/vehicles (18,770, with more fields).
     */
    private const int RECORDS_PER_SECOND = 200;

    /**
     * @param string $unit  self::SECONDS (a few, uncounted) or self::MINUTES
     * @param int    $count the minutes, rounded up
     */
    private function __construct(
        public string $unit,
        public int $count,
    ) {
    }

    public static function of(int $records): self
    {
        $seconds = $records / self::RECORDS_PER_SECOND;

        return $seconds <= 20 ? new self(self::SECONDS, 0) : new self(self::MINUTES, (int) ceil($seconds / 60));
    }
}
