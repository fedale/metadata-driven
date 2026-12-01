<?php

declare(strict_types=1);

namespace App\Module\Preference\Application;

use App\Module\Preference\Contract\Preference;
use App\Module\Preference\Contract\PreferenceChoicesInterface;
use App\Module\Preference\Contract\PreferenceLevel;
use App\Module\Preference\Contract\PreferencesInterface;
use Symfony\Component\Intl\Locales;
use Symfony\Contracts\Translation\TranslatorInterface;

final class PreferenceChoices implements PreferenceChoicesInterface
{
    public function __construct(
        private readonly PreferencesInterface $preferences,
        private readonly TranslatorInterface $translator,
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
        foreach ($this->preferences->values($preference) as $value) {
            $choices[$this->label($preference, $value)] = $value;
        }

        return $choices;
    }

    public function label(Preference $preference, string $value): string
    {
        if (PreferencesInterface::AUTO === $value) {
            return $this->translator->trans('preference.'.$preference->value.'.auto');
        }

        return match ($preference) {
            Preference::Theme => $this->translator->trans('preference.theme.'.$value),
            // In its own language, as the language menu of the top bar shows it.
            Preference::Locale => Locales::exists($value) ? mb_convert_case(Locales::getName($value, $value), \MB_CASE_TITLE) : $value,
        };
    }
}
