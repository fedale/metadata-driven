<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

/**
 * The type of a field or a variable, as far as rules care: it decides the operators that apply,
 * how a literal is read, and how two values compare (numbers as numbers, dates as dates, text
 * case-sensitively, except for contains / starts_with / ends_with, which ignore case).
 */
enum ValueType: string
{
    case Text = 'text';
    /** One of fixed values (a select, a status). */
    case Choice = 'choice';
    /** A record's or a user's id: a UUID or an integer, compared as text. */
    case Id = 'id';
    case Number = 'number';
    case Boolean = 'boolean';
    /** Y-m-d. */
    case Date = 'date';
    /** A moment, with its time zone. */
    case DateTime = 'datetime';
    /** H:i:s. */
    case Time = 'time';
    /** Several texts (tags, the roles of a user): contains means "has this item". */
    case List = 'list';

    /**
     * @return list<Operator>
     */
    public function operators(): array
    {
        return match ($this) {
            self::Text => [Operator::Eq, Operator::Neq, Operator::Contains, Operator::NotContains, Operator::StartsWith, Operator::EndsWith, Operator::In, Operator::Empty, Operator::NotEmpty],
            self::Choice, self::Id => [Operator::Eq, Operator::Neq, Operator::In, Operator::Empty, Operator::NotEmpty],
            self::Number, self::Date, self::DateTime, self::Time => [Operator::Eq, Operator::Neq, Operator::Lt, Operator::Lte, Operator::Gt, Operator::Gte, Operator::Between, Operator::In, Operator::Empty, Operator::NotEmpty],
            self::Boolean => [Operator::Eq, Operator::Neq, Operator::Empty, Operator::NotEmpty],
            self::List => [Operator::Contains, Operator::NotContains, Operator::Empty, Operator::NotEmpty],
        };
    }

    /**
     * Whether a value of type $other can be compared with one of this type: the same type, or
     * two kinds of text (a choice or an id compared with a text). A list compares its items:
     * a list variable may be the value of "in", and a text the value of a list's "contains".
     */
    public function accepts(self $other): bool
    {
        $textual = [self::Text, self::Choice, self::Id];

        return $this === $other || (\in_array($this, $textual, true) && \in_array($other, $textual, true));
    }
}
