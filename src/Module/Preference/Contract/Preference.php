<?php

declare(strict_types=1);

namespace App\Module\Preference\Contract;

/**
 * A preference chosen at three levels, the system, a workspace and an account, each inheriting the
 * one above (docs/settings.md). Its value is the key of a setting of fedale/setting-bundle, in the
 * namespace PreferencesInterface::NAMESPACE, and of a column of the account's profile.
 */
enum Preference: string
{
    /** The colour theme: light, dark, or auto (the device's). */
    case Theme = 'theme';

    /** The language: one of the enabled locales, or auto (the browser's). */
    case Locale = 'locale';

    /** The time zone the moments are shown in: an IANA zone, or auto (the browser's, else UTC). */
    case Timezone = 'timezone';

    /** How a day is written: Formats::DATE_FORMATS, or auto (the language's). */
    case DateFormat = 'date_format';

    /** How a time of day is written: Formats::TIME_FORMATS, or auto (the language's). */
    case TimeFormat = 'time_format';

    /** How a number is written: Formats::NUMBER_FORMATS, or auto (the language's). */
    case NumberFormat = 'number_format';

    /** The first day of the calendars' weeks: Formats::WEEK_STARTS, or auto (the language's). */
    case WeekStart = 'week_start';

    /**
     * The formats, as against the appearance (theme, language): a section of their own on the
     * settings pages.
     *
     * @return list<self>
     */
    public static function formats(): array
    {
        return [self::Timezone, self::DateFormat, self::TimeFormat, self::NumberFormat, self::WeekStart];
    }
}
