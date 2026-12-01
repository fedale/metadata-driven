<?php

declare(strict_types=1);

namespace App\Module\Preference\Application;

use App\Module\Preference\Contract\AccountPreferencesInterface;
use App\Module\Preference\Contract\Dto\Formats;
use App\Module\Preference\Contract\FormatsInterface;
use App\Module\Preference\Contract\Preference;
use App\Module\Preference\Contract\PreferencesInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Translation\LocaleSwitcher;

final class CurrentFormats implements FormatsInterface
{
    public function __construct(
        private readonly PreferencesInterface $preferences,
        private readonly AccountPreferencesInterface $account,
        private readonly RequestStack $requests,
        private readonly LocaleSwitcher $locales,
    ) {
    }

    public function current(): Formats
    {
        $choices = [];
        foreach (Preference::formats() as $preference) {
            $choices[$preference->value] = $this->account->chosen($preference);
        }

        return $this->resolve($choices, $this->locales->getLocale(), $this->browserTimezone());
    }

    public function forAccount(array $choices, string $locale): Formats
    {
        return $this->resolve($choices, $locale, self::FALLBACK_TIMEZONE);
    }

    /**
     * @param array<string, string|null> $choices
     */
    private function resolve(array $choices, string $locale, string $automaticTimezone): Formats
    {
        $value = fn (Preference $preference): string => $this->preferences->resolve($preference, $choices[$preference->value] ?? null)->value;
        $timezone = $value(Preference::Timezone);

        return new Formats(
            $locale,
            PreferencesInterface::AUTO === $timezone ? $automaticTimezone : $timezone,
            $value(Preference::DateFormat),
            $value(Preference::TimeFormat),
            $value(Preference::NumberFormat),
            $value(Preference::WeekStart),
        );
    }

    /** The browser's time zone, if its cookie names a real one. */
    private function browserTimezone(): string
    {
        $cookie = $this->requests->getMainRequest()?->cookies->getString(self::TIMEZONE_COOKIE) ?? '';

        return \in_array($cookie, \DateTimeZone::listIdentifiers(), true) ? $cookie : self::FALLBACK_TIMEZONE;
    }
}
