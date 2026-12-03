<?php

declare(strict_types=1);

namespace App\Module\Preference\UI\Console;

use App\Module\Preference\Application\SettingsAdministration;
use App\Shared\SystemLog\SystemCommand;
use Fedale\SettingBundle\Contract\TenantProviderInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Deletes a free-form setting of fedale/setting-bundle: the system's value (or the code's default)
 * applies again.
 */
#[AsCommand(name: 'setting:delete', description: 'Delete a free-form setting of fedale/setting-bundle')]
#[SystemCommand]
final class DeleteSettingConsoleCommand
{
    public function __construct(
        private readonly SettingsAdministration $settings,
        private readonly TenantProviderInterface $tenants,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The key')] string $key,
        #[Option('The tenant: 0 for the system, a workspace\'s number; the command\'s workspace by default')] ?int $tenant = null,
    ): int {
        if (!$this->settings->deleteFree($tenant ?? $this->tenants->getCurrentTenantId(), $key)) {
            $io->error(\sprintf('No setting %s there.', $key));

            return Command::FAILURE;
        }
        $io->success(\sprintf('Setting %s deleted.', $key));

        return Command::SUCCESS;
    }
}
