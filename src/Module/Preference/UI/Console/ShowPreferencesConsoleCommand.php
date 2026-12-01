<?php

declare(strict_types=1);

namespace App\Module\Preference\UI\Console;

use App\Module\Preference\Contract\Preference;
use App\Module\Preference\Contract\PreferenceLevel;
use App\Module\Preference\Contract\PreferencesInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The preferences of the workspace (--workspace, else the default one) and of the system: what each
 * level stores, and what a member who chooses nothing gets.
 */
#[AsCommand(name: 'preferences:show', description: 'Show the preferences (theme, language, formats) of the workspace and of the system, and what a member inherits')]
final class ShowPreferencesConsoleCommand
{
    public function __construct(private readonly PreferencesInterface $preferences)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $rows = [];
        foreach (Preference::cases() as $preference) {
            $member = $this->preferences->inheritedBy($preference, PreferenceLevel::Account);
            $rows[] = [
                $preference->value,
                $this->preferences->hasWorkspace() ? ($this->preferences->storedAt($preference, PreferenceLevel::Workspace) ?? '(inherit)') : '-',
                $this->preferences->storedAt($preference, PreferenceLevel::System) ?? '(auto)',
                \sprintf('%s (%s)', $member->value, $member->level->value),
            ];
        }
        $io->table(['Preference', 'Workspace', 'System', 'A member gets'], $rows);

        return Command::SUCCESS;
    }
}
