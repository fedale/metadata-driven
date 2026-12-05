<?php

declare(strict_types=1);

namespace App\Module\Record\Application\Activity;

/**
 * A value in a record's history, for the page to format in its reader's formats: a text, a
 * number, a yes or no, a date or a time; nothing; a related record they may not see, or one
 * gone since.
 */
final readonly class HistoryValue
{
    public const string TEXT = 'text';
    public const string NUMBER = 'number';
    public const string BOOLEAN = 'boolean';
    public const string DATE = 'date';
    public const string DATETIME = 'datetime';
    public const string TIME = 'time';
    public const string EMPTY = 'empty';
    public const string HIDDEN = 'hidden';
    public const string GONE = 'gone';

    private function __construct(
        public string $kind,
        public string|bool|null $value = null,
        public int $decimals = 0,
    ) {
    }

    public static function text(string $text): self
    {
        return new self(self::TEXT, $text);
    }

    public static function number(int|float|string $number, int $decimals): self
    {
        return new self(self::NUMBER, (string) $number, $decimals);
    }

    public static function boolean(bool $value): self
    {
        return new self(self::BOOLEAN, $value);
    }

    /**
     * @param self::DATE|self::DATETIME|self::TIME $kind
     */
    public static function date(string $value, string $kind): self
    {
        return new self($kind, $value);
    }

    public static function empty(): self
    {
        return new self(self::EMPTY);
    }

    public static function hidden(): self
    {
        return new self(self::HIDDEN);
    }

    public static function gone(): self
    {
        return new self(self::GONE);
    }
}
