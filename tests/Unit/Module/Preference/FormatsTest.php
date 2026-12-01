<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Preference;

use App\Module\Preference\Contract\Dto\Formats;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * How the formats write dates, times and numbers: the language's conventions, or the format chosen.
 */
final class FormatsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function dates(): iterable
    {
        yield 'Italian' => ['it', 'auto', '12/03/2024'];
        yield 'English' => ['en', 'auto', '3/12/2024'];
        yield 'medium' => ['it', 'medium', '12 mar 2024'];
        yield 'day first' => ['en', 'dmy', '12/03/2024'];
        yield 'month first' => ['it', 'mdy', '03/12/2024'];
        yield 'dots' => ['en', 'dmy_dot', '12.03.2024'];
        yield 'ISO' => ['it', 'iso', '2024-03-12'];
    }

    #[DataProvider('dates')]
    public function testWritesADay(string $locale, string $format, string $expected): void
    {
        self::assertSame($expected, (new Formats($locale, 'UTC', dateFormat: $format))->date(new \DateTimeImmutable('2024-03-12')));
    }

    public function testADayIsNotMovedToTheTimeZone(): void
    {
        // A day stored as midnight UTC stays the 12th, even far west of Greenwich.
        self::assertSame('2024-03-12', (new Formats('en', 'America/Los_Angeles', dateFormat: 'iso'))->date(new \DateTimeImmutable('2024-03-12')));
    }

    public function testWritesATimeOfDay(): void
    {
        $time = new \DateTimeImmutable('2024-03-12 14:30:15');

        self::assertSame('14:30', (new Formats('it', 'UTC'))->time($time));
        self::assertSame("2:30\u{202F}PM", (new Formats('en', 'UTC'))->time($time));
        self::assertSame('14:30:15', (new Formats('en', 'UTC', timeFormat: '24h'))->time($time, true));
        self::assertSame('2:30 PM', (new Formats('it', 'UTC', timeFormat: '12h'))->time($time));
    }

    public function testWritesAMomentInTheTimeZone(): void
    {
        $moment = new \DateTimeImmutable('2024-03-12 23:30:00', new \DateTimeZone('UTC'));

        self::assertSame('13/03/2024, 00:30', (new Formats('it', 'Europe/Rome'))->dateTime($moment));
        self::assertSame('2024-03-12 4:30 PM', (new Formats('en', 'America/Los_Angeles', dateFormat: 'iso', timeFormat: '12h'))->dateTime($moment));
        // A time zone PHP doesn't know: UTC.
        self::assertSame('2024-03-12 23:30', (new Formats('en', 'Mars/Olympus', dateFormat: 'iso', timeFormat: '24h'))->dateTime($moment));
    }

    public function testWritesANumber(): void
    {
        self::assertSame('1.234,56', (new Formats('it', 'UTC'))->number(1234.56, 2));
        self::assertSame('1,234.56', (new Formats('en', 'UTC'))->number('1234.56', 2));
        self::assertSame('1,235', (new Formats('en', 'UTC'))->number(1234.56, 0));
        self::assertSame("1\u{00A0}234,56", (new Formats('en', 'UTC', numberFormat: 'space_comma'))->number(1234.56, 2));
        self::assertSame("1'234.56", (new Formats('it', 'UTC', numberFormat: 'apostrophe_dot'))->number(1234.56, 2));
        self::assertSame('1234.5', (new Formats('it', 'UTC', numberFormat: 'none_dot'))->number(1234.5, 1));
    }

    public function testTheFirstDayOfTheWeekAndThePickersDateFormat(): void
    {
        self::assertSame(1, (new Formats('it', 'UTC'))->firstDayOfWeek());
        self::assertSame(0, (new Formats('en', 'UTC'))->firstDayOfWeek());
        self::assertSame(6, (new Formats('it', 'UTC', weekStart: 'saturday'))->firstDayOfWeek());

        self::assertSame('d/m/Y', (new Formats('it', 'UTC'))->pickerDateFormat());
        self::assertSame('m/d/Y', (new Formats('en', 'UTC'))->pickerDateFormat());
        self::assertSame('Y-m-d', (new Formats('en', 'UTC', dateFormat: 'iso'))->pickerDateFormat());
        self::assertSame('j M Y', (new Formats('en', 'UTC', dateFormat: 'medium'))->pickerDateFormat());
    }
}
