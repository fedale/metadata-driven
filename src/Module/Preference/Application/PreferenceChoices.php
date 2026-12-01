<?php

declare(strict_types=1);

namespace App\Module\Preference\Application;

use App\Module\Preference\Contract\Dto\Formats;
use App\Module\Preference\Contract\FormatsInterface;
use App\Module\Preference\Contract\Preference;
use App\Module\Preference\Contract\PreferenceChoicesInterface;
use App\Module\Preference\Contract\PreferenceLevel;
use App\Module\Preference\Contract\PreferencesInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Intl\Locales;
use Symfony\Component\Intl\Timezones;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The formats are labelled by an example, as they write it in the user's language: 12/03/2024,
 * 14:30, 1.234,56; the time zones by their offset and name, "(GMT+01:00) Central European Time
 * (Rome)", in the order of their offsets.
 */
final class PreferenceChoices implements PreferenceChoicesInterface
{
    /** The moment the examples write: 12 March 2024, 14:30. */
    private const string EXAMPLE = '2024-03-12 14:30:00';

    private const float EXAMPLE_NUMBER = 1234.56;

    /** A Sunday: the day names are the days after it. */
    private const string A_SUNDAY = '2024-03-10';

    public function __construct(
        private readonly PreferencesInterface $preferences,
        private readonly TranslatorInterface $translator,
        private readonly RequestStack $requests,
    ) {
    }

    public function choices(Preference $preference, PreferenceLevel $level): array
    {
        $choices = [];
        if (PreferenceLevel::System === $level) {
            // Nothing stored at the system's level is automatic: no "auto" to store there.
            $choices[$this->label($preference, PreferencesInterface::AUTO)] = '';
        } else {
            $inherited = $this->preferences->inheritedBy($preference, $level);
            $choices[$this->translator->trans('preference.inherit.'.$inherited->level->value, ['%value%' => $this->label($preference, $inherited->value)])] = '';
            $choices[$this->label($preference, PreferencesInterface::AUTO)] = PreferencesInterface::AUTO;
        }
        $values = $this->preferences->values($preference);
        if (Preference::Timezone === $preference) {
            $offsets = array_combine($values, array_map(self::offset(...), $values));
            usort($values, static fn (string $a, string $b): int => [$offsets[$a], $a] <=> [$offsets[$b], $b]);
        }
        foreach ($values as $value) {
            $choices[$this->label($preference, $value)] = $value;
        }

        return $choices;
    }

    public function label(Preference $preference, string $value): string
    {
        $locale = $this->translator->getLocale();
        $auto = PreferencesInterface::AUTO === $value;
        $formats = new Formats(
            $locale,
            FormatsInterface::FALLBACK_TIMEZONE,
            Preference::DateFormat === $preference ? $value : Formats::AUTO,
            Preference::TimeFormat === $preference ? $value : Formats::AUTO,
            Preference::NumberFormat === $preference ? $value : Formats::AUTO,
            Preference::WeekStart === $preference ? $value : Formats::AUTO,
        );
        $example = new \DateTimeImmutable(self::EXAMPLE);

        if ($auto && \in_array($preference, [Preference::Theme, Preference::Locale], true)) {
            return $this->translator->trans('preference.'.$preference->value.'.auto');
        }
        if ($auto && Preference::Timezone === $preference) {
            return $this->translator->trans('preference.timezone.auto', ['%zone%' => $this->browserTimezone() ?? FormatsInterface::FALLBACK_TIMEZONE]);
        }

        $label = match ($preference) {
            Preference::Theme => $this->translator->trans('preference.theme.'.$value),
            // In its own language, as the language menu of the top bar shows it.
            Preference::Locale => Locales::exists($value) ? mb_convert_case(Locales::getName($value, $value), \MB_CASE_TITLE) : $value,
            Preference::Timezone => $this->timezone($value, $locale),
            Preference::DateFormat => $formats->date($example),
            Preference::TimeFormat => $formats->time($example),
            Preference::NumberFormat => $formats->number(self::EXAMPLE_NUMBER, 2),
            Preference::WeekStart => $this->dayName($formats->firstDayOfWeek(), $locale),
        };

        // A format that follows the language says so, with what the language gives.
        return $auto ? $this->translator->trans('preference.from_language', ['%example%' => $label]) : $label;
    }

    private function timezone(string $zone, string $locale): string
    {
        // Not every zone PHP knows has a name in the ICU data (UTC, the Etc/ ones): its id then.
        try {
            return \sprintf('(%s) %s', Timezones::getGmtOffset($zone, null, $locale), Timezones::getName($zone, $locale));
        } catch (\Throwable) {
            return $zone;
        }
    }

    private static function offset(string $zone): int
    {
        try {
            return (new \DateTimeZone($zone))->getOffset(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        } catch (\Exception) {
            return 0;
        }
    }

    /** The name of a day of the week, 0 Sunday … 6 Saturday, in the language: "Monday". */
    private function dayName(int $day, string $locale): string
    {
        $date = (new \DateTimeImmutable(self::A_SUNDAY))->modify(\sprintf('+%d days', $day));
        $name = (new \IntlDateFormatter($locale, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, 'UTC', null, 'EEEE'))->format($date);

        return \is_string($name) ? mb_convert_case($name, \MB_CASE_TITLE) : $date->format('l');
    }

    private function browserTimezone(): ?string
    {
        $cookie = $this->requests->getMainRequest()?->cookies->getString(FormatsInterface::TIMEZONE_COOKIE) ?? '';

        return \in_array($cookie, \DateTimeZone::listIdentifiers(), true) ? $cookie : null;
    }
}
