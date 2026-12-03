<?php

declare(strict_types=1);

namespace App\Module\Preference\UI\Console;

use App\Module\Preference\Application\InvalidSetting;
use App\Module\Preference\Application\SettingsAdministration;
use App\Shared\SystemLog\SystemCommand;
use Fedale\SettingBundle\Contract\TenantProviderInterface;
use Fedale\SettingBundle\Scoped\Scope;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Removes a scoped setting of fedale/setting-bundle, declared or not any more: its scope inherits
 * again.
 */
#[AsCommand(name: 'setting:scoped:delete', description: 'Remove a scoped setting of fedale/setting-bundle')]
#[SystemCommand]
final class DeleteScopedSettingConsoleCommand
{
    public function __construct(
        private readonly SettingsAdministration $settings,
        private readonly TenantProviderInterface $tenants,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The namespace')] string $namespace,
        #[Argument('The key')] string $key,
        #[Option('global, or <level>:<id> (grid:users)')] string $scope = Scope::GLOBAL_LEVEL,
        #[Option('The tenant: 0 for the system, a workspace\'s number; the command\'s workspace by default')] ?int $tenant = null,
    ): int {
        try {
            $this->settings->deleteScoped($tenant ?? $this->tenants->getCurrentTenantId(), $namespace, SettingsAdministration::scope($scope), $key);
        } catch (InvalidSetting $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }
        $io->success(\sprintf('Setting %s %s removed.', $namespace, $key));

        return Command::SUCCESS;
    }
}
