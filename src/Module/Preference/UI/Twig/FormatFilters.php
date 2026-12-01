<?php

declare(strict_types=1);

namespace App\Module\Preference\UI\Twig;

use App\Module\Preference\Contract\Dto\Formats;
use App\Module\Preference\Contract\FormatsInterface;
use Twig\Attribute\AsTwigFilter;

/**
 * Dates, times and numbers written in the formats of the request (FormatsInterface::current()), or
 * in the ones given (an email's recipient's): {{ run.startedAt|md_datetime }}. Null or empty
 * writes nothing; a string is read as a date first.
 */
final class FormatFilters
{
    public function __construct(private readonly FormatsInterface $formats)
    {
    }

    /** A calendar day, as it is. */
    #[AsTwigFilter('md_date')]
    public function date(\DateTimeInterface|string|null $value, ?Formats $formats = null): string
    {
        $date = self::read($value);

        return null === $date ? '' : ($formats ?? $this->formats->current())->date($date);
    }

    /** A time of day, as it is. */
    #[AsTwigFilter('md_time')]
    public function time(\DateTimeInterface|string|null $value, bool $seconds = false, ?Formats $formats = null): string
    {
        $time = self::read($value);

        return null === $time ? '' : ($formats ?? $this->formats->current())->time($time, $seconds);
    }

    /** A moment, in the time zone. */
    #[AsTwigFilter('md_datetime')]
    public function dateTime(\DateTimeInterface|string|null $value, ?Formats $formats = null): string
    {
        $moment = self::read($value);

        return null === $moment ? '' : ($formats ?? $this->formats->current())->dateTime($moment);
    }

    #[AsTwigFilter('md_number')]
    public function number(int|float|string|null $value, int $decimals = 0, ?Formats $formats = null): string
    {
        return null === $value || '' === $value || !is_numeric($value) ? '' : ($formats ?? $this->formats->current())->number($value, $decimals);
    }

    private static function read(\DateTimeInterface|string|null $value): ?\DateTimeInterface
    {
        if (null === $value || $value instanceof \DateTimeInterface) {
            return $value;
        }
        try {
            return '' === trim($value) ? null : new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }
}
