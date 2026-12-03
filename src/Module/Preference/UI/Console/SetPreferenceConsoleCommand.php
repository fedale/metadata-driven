<?php

declare(strict_types=1);

namespace App\Module\Preference\UI\Console;

use App\Module\Preference\Application\PreferenceSettings;
use App\Module\Preference\Contract\Preference;
use App\Module\Preference\Contract\PreferenceLevel;
use App\Module\Preference\Contract\PreferencesInterface;
use App\Shared\SystemLog\SystemCommand;
use Fedale\SettingBundle\Exception\SettingValidationException;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Sets a preference of the workspace (--workspace, else the default one) or, with --system, of the
 * system; "inherit" clears it. The counterpart of /admin/settings and /console/settings.
 */
#[AsCommand(name: 'preferences:set', description: 'Set a preference (theme, language, a format) of the workspace, or of the system with --system')]
#[SystemCommand]
final class SetPreferenceConsoleCommand
{
    public function __construct(
        private readonly PreferenceSettings $settings,
        private readonly PreferencesInterface $preferences,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The preference: theme, locale, timezone, date_format, time_format, number_format or week_start')] string $preference,
        #[Argument('A value of it (dark, it, Europe/Rome, iso…), auto, or inherit to clear it')] string $value,
        #[Option('Set the system\'s value, the default of every workspace and of the console')] bool $system = false,
    ): int {
        $key = Preference::tryFrom($preference);
        if (null === $key) {
            $io->error(\sprintf('Unknown preference "%s": one of %s.', $preference, implode(', ', array_column(Preference::cases(), 'value'))));

            return Command::INVALID;
        }
        $level = $system ? PreferenceLevel::System : PreferenceLevel::Workspace;
        if (PreferenceLevel::Workspace === $level && !$this->preferences->hasWorkspace()) {
            $io->error('No workspace: name one with --workspace, or set the system\'s with --system.');

            return Command::INVALID;
        }
        $clear = 'inherit' === $value || (PreferenceLevel::System === $level && PreferencesInterface::AUTO === $value);
        try {
            $this->settings->save($level, [$key->value => $clear ? null : $value]);
        } catch (SettingValidationException $e) {
            $io->error(\sprintf('"%s" is not a %s: %s (or auto, inherit).', $value, $key->value, Preference::Timezone === $key ? 'an IANA time zone, such as Europe/Rome' : implode(', ', $this->preferences->values($key))));

            return Command::FAILURE;
        }
        $io->success(\sprintf('The %s of the %s is %s.', $key->value, $level->value, $clear ? (PreferenceLevel::System === $level ? 'automatic' : 'inherited') : $value));

        return Command::SUCCESS;
    }
}
