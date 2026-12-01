<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Preference;

use App\Module\Preference\Application\PreferenceSettings;
use App\Module\Preference\Contract\FormatsInterface;
use App\Module\Preference\Contract\Preference;
use App\Module\Preference\Contract\PreferenceLevel;
use App\Module\Preference\Contract\PreferencesInterface;
use Fedale\SettingBundle\Exception\SettingValidationException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The chain of a preference: the account's, else the workspace's, else the system's, else
 * automatic; and the preferences:* commands.
 */
final class PreferencesTest extends KernelTestCase
{
    public function testEachLevelInheritsTheOneAbove(): void
    {
        $preferences = $this->preferences();
        self::assertTrue($preferences->hasWorkspace());
        $resolved = $preferences->resolve(Preference::Theme, null);
        self::assertSame(['auto', PreferenceLevel::Automatic], [$resolved->value, $resolved->level]);

        $this->settings()->save(PreferenceLevel::System, ['theme' => 'dark']);
        $resolved = $preferences->resolve(Preference::Theme, null);
        self::assertSame(['dark', PreferenceLevel::System], [$resolved->value, $resolved->level]);

        $this->settings()->save(PreferenceLevel::Workspace, ['theme' => 'light']);
        $resolved = $preferences->resolve(Preference::Theme, null);
        self::assertSame(['light', PreferenceLevel::Workspace], [$resolved->value, $resolved->level]);
        // What the workspace inherits, for its "inherit" choice: the system's.
        $inherited = $preferences->inheritedBy(Preference::Theme, PreferenceLevel::Workspace);
        self::assertSame(['dark', PreferenceLevel::System], [$inherited->value, $inherited->level]);

        // The account's choice comes first; auto too, even under a workspace's theme.
        self::assertSame('dark', $preferences->resolve(Preference::Theme, 'dark')->value);
        $resolved = $preferences->resolve(Preference::Theme, 'auto');
        self::assertSame(['auto', PreferenceLevel::Account], [$resolved->value, $resolved->level]);
        // A value no longer offered inherits.
        self::assertSame(PreferenceLevel::Workspace, $preferences->resolve(Preference::Theme, 'sepia')->level);

        // The workspace may choose automatic over the system's theme.
        $this->settings()->save(PreferenceLevel::Workspace, ['theme' => 'auto']);
        $resolved = $preferences->resolve(Preference::Theme, null);
        self::assertSame(['auto', PreferenceLevel::Workspace], [$resolved->value, $resolved->level]);

        // Cleared, it inherits again.
        $this->settings()->save(PreferenceLevel::Workspace, ['theme' => null]);
        self::assertNull($preferences->storedAt(Preference::Theme, PreferenceLevel::Workspace));
        self::assertSame(PreferenceLevel::System, $preferences->resolve(Preference::Theme, null)->level);
    }

    public function testTheFormatsFollowTheSameChain(): void
    {
        $formats = self::getContainer()->get(FormatsInterface::class);
        self::assertSame(['auto', 'UTC'], [$formats->current()->dateFormat, $formats->current()->timezone]);

        $this->settings()->save(PreferenceLevel::System, ['date_format' => 'iso', 'timezone' => 'Europe/Rome']);
        $this->settings()->save(PreferenceLevel::Workspace, ['number_format' => 'dot_comma']);
        $current = $formats->current();
        self::assertSame(['iso', 'Europe/Rome', 'dot_comma'], [$current->dateFormat, $current->timezone, $current->numberFormat]);

        // An email's recipient: their own choices over the workspace's and the system's.
        $theirs = $formats->forAccount(['date_format' => 'dmy', 'timezone' => 'auto'], 'it');
        self::assertSame(['dmy', 'dot_comma', 'it'], [$theirs->dateFormat, $theirs->numberFormat, $theirs->locale]);
        // Automatic, with no browser to ask: UTC.
        self::assertSame('UTC', $theirs->timezone);

        self::assertSame(Command::SUCCESS, (new CommandTester((new Application(self::bootKernel()))->find('preferences:set')))->execute(['preference' => 'week_start', 'value' => 'sunday']));
        self::assertSame(0, $formats->current()->firstDayOfWeek());
    }

    public function testRefusesAValueThatIsNoChoice(): void
    {
        $this->expectException(SettingValidationException::class);
        $this->settings()->save(PreferenceLevel::Workspace, ['locale' => 'fr']);
    }

    public function testTheCommandsSetAndShowThePreferences(): void
    {
        $application = new Application(self::bootKernel());
        $set = new CommandTester($application->find('preferences:set'));

        self::assertSame(Command::SUCCESS, $set->execute(['preference' => 'locale', 'value' => 'it', '--system' => true]));
        self::assertSame(Command::SUCCESS, $set->execute(['preference' => 'theme', 'value' => 'dark']));
        self::assertSame('it', $this->preferences()->storedAt(Preference::Locale, PreferenceLevel::System));
        self::assertSame('dark', $this->preferences()->storedAt(Preference::Theme, PreferenceLevel::Workspace));

        $show = new CommandTester($application->find('preferences:show'));
        self::assertSame(Command::SUCCESS, $show->execute([]));
        self::assertMatchesRegularExpression('/theme\s+dark\s+\(auto\)\s+dark \(workspace\)/', $show->getDisplay());
        self::assertMatchesRegularExpression('/locale\s+\(inherit\)\s+it\s+it \(system\)/', $show->getDisplay());

        self::assertSame(Command::SUCCESS, $set->execute(['preference' => 'theme', 'value' => 'inherit']));
        self::assertNull($this->preferences()->storedAt(Preference::Theme, PreferenceLevel::Workspace));

        self::assertSame(Command::FAILURE, $set->execute(['preference' => 'theme', 'value' => 'sepia']));
        self::assertStringContainsString('light, dark', $set->getDisplay());
        self::assertSame(Command::INVALID, $set->execute(['preference' => 'colour', 'value' => 'red']));
    }

    private function settings(): PreferenceSettings
    {
        return self::getContainer()->get(PreferenceSettings::class);
    }

    private function preferences(): PreferencesInterface
    {
        return self::getContainer()->get(PreferencesInterface::class);
    }
}
