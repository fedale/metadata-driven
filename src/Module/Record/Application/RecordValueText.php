<?php

declare(strict_types=1);

namespace App\Module\Record\Application;

use App\Module\FieldType\Contract\Dto\Widget;
use App\Module\FieldType\Contract\Dto\WidgetKind;
use App\Module\Preference\Contract\Dto\Formats;
use Symfony\Component\Intl\Countries;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\Intl\Exception\MissingResourceException;
use Symfony\Component\Intl\Languages;

/**
 * The value of a field as a text, in someone's formats: what a grid's cell and a dashboard's say.
 */
final class RecordValueText
{
    /**
     * @param string|null $linked the names of the records a relation or a many-to-many field points
     *                            at, or of its files: not in the value, for the caller to give
     */
    public static function of(Widget $widget, mixed $value, Formats $formats, ?string $linked = null): string
    {
        return match (true) {
            WidgetKind::Relation === $widget->kind && $widget->isMultiple(), WidgetKind::Media === $widget->kind => $linked ?? '',
            null === $value => '',
            WidgetKind::Relation === $widget->kind => $linked ?? (\is_string($value) ? RecordLabels::fallback($value) : ''),
            WidgetKind::Choice === $widget->kind && \is_scalar($value) => $widget->choices()[(string) $value] ?? (string) $value,
            // The labels of a tags field, joined as the export writes them.
            WidgetKind::Tags === $widget->kind => \is_array($value) ? implode(', ', array_filter($value, \is_string(...))) : '',
            \is_string($value) && \in_array($widget->kind, [WidgetKind::Country, WidgetKind::Language, WidgetKind::Currency], true) => self::codeName($widget->kind, $value),
            \is_bool($value) => $value ? '✓' : '✗',
            \in_array($widget->kind, [WidgetKind::Date, WidgetKind::DateTime, WidgetKind::Time], true) => self::when($widget, $value, $formats),
            \in_array($widget->kind, [WidgetKind::Integer, WidgetKind::Number], true) && is_numeric($value) => $formats->number($value, self::decimals($widget)),
            \is_scalar($value) => (string) $value,
            default => '',
        };
    }

    /**
     * A date, a time or a date and time, in the user's formats: a moment (a date and time) in
     * their time zone, a day or a time of day as it is. A value that is no date is written as it
     * is.
     */
    public static function when(Widget $widget, mixed $value, Formats $formats): string
    {
        if (null === $value || '' === $value) {
            return '';
        }
        if (!$value instanceof \DateTimeInterface) {
            try {
                $value = new \DateTimeImmutable(\is_scalar($value) ? (string) $value : '');
            } catch (\Exception) {
                return \is_scalar($value) ? (string) $value : '';
            }
        }

        return match ($widget->kind) {
            WidgetKind::DateTime => $formats->dateTime($value),
            WidgetKind::Time => $formats->time($value, true === ($widget->options['seconds'] ?? false)),
            default => $formats->date($value),
        };
    }

    /** The decimals a number field shows: its scale (2 by default), none for an integer. */
    public static function decimals(Widget $widget): int
    {
        return WidgetKind::Integer === $widget->kind ? 0 : (\is_int($widget->options['scale'] ?? null) ? $widget->options['scale'] : 2);
    }

    /**
     * The name of a code in the user's language; the code itself when the list lacks it.
     */
    private static function codeName(WidgetKind $kind, string $code): string
    {
        try {
            return match ($kind) {
                WidgetKind::Country => Countries::getName($code),
                WidgetKind::Language => Languages::getName($code),
                default => Currencies::getName($code),
            };
        } catch (MissingResourceException) {
            return $code;
        }
    }
}
