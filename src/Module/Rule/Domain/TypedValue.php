<?php

declare(strict_types=1);

namespace App\Module\Rule\Domain;

use App\Module\Rule\Contract\ValueType;

/**
 * Values read as their type, so that the PHP evaluator and the SQL compiler compare the same
 * things: a text as a string, an id as lower-case text, a number as a float, a date as Y-m-d, a
 * moment as a DateTimeImmutable, a time as H:i:s, a list as strings.
 */
final class TypedValue
{
    /**
     * The value in its canonical form; null stays null.
     *
     * @throws \UnexpectedValueException a value that is none of the type
     */
    public static function normalize(mixed $value, ValueType $type): mixed
    {
        if (null === $value) {
            return null;
        }

        return match ($type) {
            ValueType::Text, ValueType::Choice => self::text($value),
            ValueType::Id => strtolower(self::text($value)),
            ValueType::Number => is_numeric($value) ? (float) $value : throw self::invalid($value, $type),
            ValueType::Boolean => self::boolean($value),
            ValueType::Date => self::date($value),
            ValueType::DateTime => self::moment($value),
            ValueType::Time => self::time($value),
            ValueType::List => \is_array($value) && array_is_list($value)
                ? array_map(self::text(...), $value)
                : throw self::invalid($value, $type),
        };
    }

    /**
     * -1, 0 or 1, as <=> does, for two normalized values of the type.
     */
    public static function compare(mixed $left, mixed $right, ValueType $type): int
    {
        return ValueType::Text === $type || ValueType::Choice === $type || ValueType::Id === $type
            ? strcmp(self::asText($left), self::asText($right)) <=> 0
            : $left <=> $right;
    }

    /**
     * A normalized scalar as text, for the text operators; anything else as ''.
     */
    public static function asText(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    /**
     * Nothing in it: null, and also an empty text or an empty list.
     */
    public static function isEmpty(mixed $value): bool
    {
        return null === $value || '' === $value || [] === $value;
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) || \is_int($value) || \is_float($value) ? (string) $value : throw self::invalid($value, ValueType::Text);
    }

    private static function boolean(mixed $value): bool
    {
        if (\is_bool($value)) {
            return $value;
        }

        return match (\is_scalar($value) ? strtolower((string) $value) : null) {
            '1', 'true' => true,
            '0', 'false' => false,
            default => throw self::invalid($value, ValueType::Boolean),
        };
    }

    private static function date(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        $date = \is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;

        return false !== $date && $date->format('Y-m-d') === $value ? $value : throw self::invalid($value, ValueType::Date);
    }

    private static function moment(mixed $value): \DateTimeImmutable
    {
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value);
        }
        // An ISO 8601 date and time, its offset included or the server's taken.
        if (\is_string($value) && 1 === preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $value)) {
            try {
                return new \DateTimeImmutable($value);
            } catch (\Exception $e) {
                throw new \UnexpectedValueException(\sprintf('"%s" is no date and time.', $value), 0, $e);
            }
        }

        throw self::invalid($value, ValueType::DateTime);
    }

    private static function time(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('H:i:s');
        }
        if (\is_string($value) && 1 === preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $value)) {
            return 5 === \strlen($value) ? $value.':00' : $value;
        }

        throw self::invalid($value, ValueType::Time);
    }

    private static function invalid(mixed $value, ValueType $type): \UnexpectedValueException
    {
        return new \UnexpectedValueException(\sprintf('A value of type %s is no %s.', get_debug_type($value), $type->value));
    }
}
