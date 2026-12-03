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
 * Sets a declared scoped setting of fedale/setting-bundle, checked like any (its type, its
 * choices, its rules, the scopes it may be set at).
 */
#[AsCommand(name: 'setting:scoped:set', description: 'Set a scoped setting of fedale/setting-bundle')]
#[SystemCommand]
final class SetScopedSettingConsoleCommand
{
    public function __construct(
        private readonly SettingsAdministration $settings,
        private readonly TenantProviderInterface $tenants,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The namespace: app.preferences, gridview.ui…')] string $namespace,
        #[Argument('The key')] string $key,
        #[Argument('The value')] string $value,
        #[Option('global, or <level>:<id> (grid:users)')] string $scope = Scope::GLOBAL_LEVEL,
        #[Option('The tenant: 0 for the system, a workspace\'s number; the command\'s workspace by default')] ?int $tenant = null,
    ): int {
        try {
            $this->settings->saveScoped($tenant ?? $this->tenants->getCurrentTenantId(), $namespace, SettingsAdministration::scope($scope), $key, $value);
        } catch (InvalidSetting $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }
        $io->success(\sprintf('Setting %s %s saved.', $namespace, $key));

        return Command::SUCCESS;
    }
}
