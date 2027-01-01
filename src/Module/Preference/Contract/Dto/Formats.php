<?php

declare(strict_types=1);

namespace App\Module\Preference\Contract\Dto;

/**
 * How dates, times and numbers are written for someone: their language, their time zone and the
 * formats chosen for them (docs/settings.md), each one AUTO when it follows the language.
 *
 * A date (a calendar day) and a time of day are written as they are; a date and time (a moment,
 * stored as TIMESTAMPTZ) is moved to the time zone first.
 */
final readonly class Formats
{
    public const string AUTO = 'auto';

    /** The date formats besides AUTO, each with the PHP date() pattern it writes (null: the language's words). */
    public const array DATE_FORMATS = ['medium' => null, 'dmy' => 'd/m/Y', 'mdy' => 'm/d/Y', 'dmy_dot' => 'd.m.Y', 'iso' => 'Y-m-d'];

    /** The time formats besides AUTO. */
    public const array TIME_FORMATS = ['24h', '12h'];

    /** The number formats besides AUTO: their thousands and decimal separators. */
    public const array NUMBER_FORMATS = [
        'comma_dot' => [',', '.'],
        'dot_comma' => ['.', ','],
        'space_comma' => ["\u{00A0}", ','],
        'apostrophe_dot' => ['\'', '.'],
        'none_dot' => ['', '.'],
    ];

    /** The first days of the week besides AUTO, with their number (0 Sunday … 6 Saturday). */
    public const array WEEK_STARTS = ['monday' => 1, 'sunday' => 0, 'saturday' => 6];

    public function __construct(
        /** The language the words and AUTO's conventions come from (en, it, fr, es, de). */
        public string $locale,
        /** An IANA time zone (Europe/Rome). */
        public string $timezone,
        public string $dateFormat = self::AUTO,
        public string $timeFormat = self::AUTO,
        public string $numberFormat = self::AUTO,
        public string $weekStart = self::AUTO,
    ) {
    }

    public function zone(): \DateTimeZone
    {
        try {
            return new \DateTimeZone($this->timezone);
        } catch (\Exception) {
            return new \DateTimeZone('UTC');
        }
    }

    /** A moment, moved to the time zone. */
    public function inZone(\DateTimeInterface $moment): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($moment)->setTimezone($this->zone());
    }

    /** A calendar day: 12/03/2024. Not moved to the time zone. */
    public function date(\DateTimeInterface $date): string
    {
        $pattern = self::DATE_FORMATS[$this->dateFormat] ?? null;
        if (null !== $pattern) {
            return $date->format($pattern);
        }

        return $this->intl($date, 'medium' === $this->dateFormat ? \IntlDateFormatter::MEDIUM : \IntlDateFormatter::SHORT, \IntlDateFormatter::NONE);
    }

    /** A time of day: 14:30, 2:30 PM. Not moved to the time zone. */
    public function time(\DateTimeInterface $time, bool $seconds = false): string
    {
        return match ($this->timeFormat) {
            '24h' => $time->format($seconds ? 'H:i:s' : 'H:i'),
            '12h' => $time->format($seconds ? 'g:i:s A' : 'g:i A'),
            default => $this->intl($time, \IntlDateFormatter::NONE, $seconds ? \IntlDateFormatter::MEDIUM : \IntlDateFormatter::SHORT),
        };
    }

    /** A moment, in the time zone: 12/03/2024 14:30. */
    public function dateTime(\DateTimeInterface $moment): string
    {
        $local = $this->inZone($moment);
        if (self::AUTO === $this->dateFormat && self::AUTO === $this->timeFormat) {
            return $this->intl($local, \IntlDateFormatter::SHORT, \IntlDateFormatter::SHORT);
        }

        return $this->date($local).' '.$this->time($local);
    }

    /** A number with this many decimals: 1.234,56. */
    public function number(int|float|string $number, int $decimals): string
    {
        $value = (float) $number;
        if (self::AUTO === $this->numberFormat || !isset(self::NUMBER_FORMATS[$this->numberFormat])) {
            $formatter = new \NumberFormatter($this->locale, \NumberFormatter::DECIMAL);
            $formatter->setAttribute(\NumberFormatter::MIN_FRACTION_DIGITS, $decimals);
            $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, $decimals);
            $formatted = $formatter->format($value);

            return false === $formatted ? number_format($value, $decimals) : $formatted;
        }
        [$thousands, $decimal] = self::NUMBER_FORMATS[$this->numberFormat];

        return number_format($value, $decimals, $decimal, $thousands);
    }

    /** The first day of the week: 0 Sunday, 1 Monday … 6 Saturday. */
    public function firstDayOfWeek(): int
    {
        if (isset(self::WEEK_STARTS[$this->weekStart])) {
            return self::WEEK_STARTS[$this->weekStart];
        }

        // IntlCalendar counts from 1, Sunday.
        return \IntlCalendar::createInstance(null, $this->locale)->getFirstDayOfWeek() - 1;
    }

    /**
     * The date format of a calendar picker (flatpickr's tokens, which for these formats are PHP's):
     * the chosen one, or the language's short one; the words of "medium" as "12 Mar 2024".
     */
    public function pickerDateFormat(): string
    {
        if ('medium' === $this->dateFormat) {
            return 'j M Y';
        }
        $pattern = self::DATE_FORMATS[$this->dateFormat] ?? null;
        if (null !== $pattern) {
            return $pattern;
        }
        $icu = (new \IntlDateFormatter($this->locale, \IntlDateFormatter::SHORT, \IntlDateFormatter::NONE, 'UTC'))->getPattern();

        return (string) preg_replace(['/d+/', '/M+/', '/y+/'], ['d', 'm', 'Y'], $icu);
    }

    private function intl(\DateTimeInterface $value, int $dateStyle, int $timeStyle): string
    {
        $formatter = new \IntlDateFormatter($this->locale, $dateStyle, $timeStyle, $value->getTimezone());
        // The short date has a 2-digit year in most languages: always 4 digits, as the grid's.
        $formatter->setPattern((string) preg_replace('/(?<!y)yy(?!y)/', 'yyyy', $formatter->getPattern()));
        $formatted = $formatter->format($value);

        return false === $formatted ? $value->format('Y-m-d H:i') : $formatted;
    }
}
