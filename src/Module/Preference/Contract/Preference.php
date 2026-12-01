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
}
