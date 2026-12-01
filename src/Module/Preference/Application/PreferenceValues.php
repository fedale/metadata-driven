<?php

declare(strict_types=1);

namespace App\Module\Preference\Application;

use App\Module\Preference\Application\Definition\ThemeSetting;
use App\Module\Preference\Contract\Dto\Formats;
use App\Module\Preference\Contract\Preference;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The values each preference offers, AUTO left out. Apart from Preferences, which reads the
 * settings: the setting definitions need these values, and the settings' resolver needs the
 * definitions.
 */
final class PreferenceValues
{
    /**
     * @param list<string> $enabledLocales
     */
    public function __construct(
        #[Autowire('%kernel.enabled_locales%')]
        private readonly array $enabledLocales,
    ) {
    }

    /**
     * @return list<string>
     */
    public function of(Preference $preference): array
    {
        return match ($preference) {
            Preference::Theme => ThemeSetting::THEMES,
            Preference::Locale => $this->enabledLocales,
            Preference::Timezone => \DateTimeZone::listIdentifiers(),
            Preference::DateFormat => array_keys(Formats::DATE_FORMATS),
            Preference::TimeFormat => Formats::TIME_FORMATS,
            Preference::NumberFormat => array_keys(Formats::NUMBER_FORMATS),
            Preference::WeekStart => array_keys(Formats::WEEK_STARTS),
        };
    }
}
