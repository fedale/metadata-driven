<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Preference;

use App\Module\Preference\Contract\Preference;
use App\Module\Preference\Contract\PreferenceLevel;
use App\Module\Preference\Contract\PreferencesInterface;
use Fedale\SettingBundle\Contract\SettingsManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The setting:* commands: every setting of fedale/setting-bundle from the command line.
 */
final class SettingCommandsTest extends KernelTestCase
{
    public function testWritesListsAndDeletesAFreeFormSetting(): void
    {
        $application = new Application(self::bootKernel());
        $set = new CommandTester($application->find('setting:set'));

        self::assertSame(Command::SUCCESS, $set->execute(['key' => 'limits.users', 'value' => '25', '--type' => 'int', '--tenant' => 0]));
        self::assertSame(25, self::getContainer()->get(SettingsManagerInterface::class)->get('limits.users', null, 0));
        self::assertSame(Command::INVALID, $set->execute(['key' => 'limits.users', 'value' => 'many', '--type' => 'int', '--tenant' => 0]));
        self::assertStringContainsString('This value is no int.', $set->getDisplay());
        self::assertSame(Command::SUCCESS, $set->execute(['key' => 'flags.beta', 'value' => 'yes', '--type' => 'bool', '--inactive' => true]));

        $list = new CommandTester($application->find('setting:list'));
        self::assertSame(Command::SUCCESS, $list->execute([]));
        self::assertMatchesRegularExpression('/0 \(system\)\s+limits\.users\s+int\s+25\s+yes/', $list->getDisplay());
        self::assertMatchesRegularExpression('/flags\.beta\s+bool\s+true\s+no/', $list->getDisplay());

        $delete = new CommandTester($application->find('setting:delete'));
        self::assertSame(Command::SUCCESS, $delete->execute(['key' => 'limits.users', '--tenant' => 0]));
        self::assertSame(Command::FAILURE, $delete->execute(['key' => 'limits.users', '--tenant' => 0]));
        self::assertNull(self::getContainer()->get(SettingsManagerInterface::class)->get('limits.users', null, 0));
    }

    public function testSetsAndRemovesAScopedSetting(): void
    {
        $application = new Application(self::bootKernel());
        $set = new CommandTester($application->find('setting:scoped:set'));

        self::assertSame(Command::SUCCESS, $set->execute(['namespace' => 'app.preferences', 'key' => 'theme', 'value' => 'dark']));
        self::assertSame('dark', self::getContainer()->get(PreferencesInterface::class)->storedAt(Preference::Theme, PreferenceLevel::Workspace));
        self::assertSame(Command::INVALID, $set->execute(['namespace' => 'app.preferences', 'key' => 'theme', 'value' => 'sepia']));
        self::assertSame(Command::INVALID, $set->execute(['namespace' => 'app.preferences', 'key' => 'theme', 'value' => 'dark', '--scope' => 'grid:users']));
        self::assertSame(Command::INVALID, $set->execute(['namespace' => 'app.branding', 'key' => 'color', 'value' => '#123456']));
        self::assertStringContainsString('are changed on their own page', $set->getDisplay());

        $list = new CommandTester($application->find('setting:list'));
        $list->execute(['--scoped' => true, '--namespace' => 'app.preferences']);
        self::assertMatchesRegularExpression('/app\.preferences\s+global\s+theme\s+dark/', $list->getDisplay());

        $delete = new CommandTester($application->find('setting:scoped:delete'));
        self::assertSame(Command::SUCCESS, $delete->execute(['namespace' => 'app.preferences', 'key' => 'theme']));
        self::assertNull(self::getContainer()->get(PreferencesInterface::class)->storedAt(Preference::Theme, PreferenceLevel::Workspace));
    }
}
