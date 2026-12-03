<?php

declare(strict_types=1);

namespace App\Module\Preference\UI\Console;

use App\Module\Preference\Application\InvalidSetting;
use App\Module\Preference\Application\SettingsAdministration;
use App\Shared\SystemLog\SystemCommand;
use Fedale\SettingBundle\Contract\TenantProviderInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Writes a free-form setting of fedale/setting-bundle, of the command's workspace unless --tenant
 * names another tenant (0: the system's).
 */
#[AsCommand(name: 'setting:set', description: 'Write a free-form setting of fedale/setting-bundle')]
#[SystemCommand]
final class SetSettingConsoleCommand
{
    public function __construct(
        private readonly SettingsAdministration $settings,
        private readonly TenantProviderInterface $tenants,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The key')] string $key,
        #[Argument('The value, read as its type')] string $value,
        #[Option('string, int, float, bool or json')] string $type = 'string',
        #[Option('The tenant: 0 for the system, a workspace\'s number; the command\'s workspace by default')] ?int $tenant = null,
        #[Option('Keep it, but not read')] bool $inactive = false,
    ): int {
        try {
            $this->settings->saveFree($tenant ?? $this->tenants->getCurrentTenantId(), $key, $type, $value, !$inactive);
        } catch (InvalidSetting $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }
        $io->success(\sprintf('Setting %s saved.', $key));

        return Command::SUCCESS;
    }
}
