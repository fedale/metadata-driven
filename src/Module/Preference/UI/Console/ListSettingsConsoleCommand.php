<?php

declare(strict_types=1);

namespace App\Module\Preference\UI\Console;

use App\Module\Preference\Application\SettingsAdministration;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Every setting stored by fedale/setting-bundle, of every tenant unless --tenant names one (0: the
 * system's): the free-form ones, or with --scoped the scoped ones.
 */
#[AsCommand(name: 'setting:list', description: 'List the settings stored by fedale/setting-bundle: the free-form ones, or the scoped ones with --scoped')]
final class ListSettingsConsoleCommand
{
    public function __construct(private readonly SettingsAdministration $settings)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('The scoped settings instead of the free-form ones')] bool $scoped = false,
        #[Option('One tenant only: 0 for the system, a workspace\'s number')] ?int $tenant = null,
        #[Option('One namespace only (scoped settings)')] ?string $namespace = null,
    ): int {
        $tenants = $this->settings->tenants();
        $where = static fn (int $id): string => \sprintf('%d %s', $id, '' === ($tenants[$id] ?? '?') ? '(system)' : '('.($tenants[$id] ?? 'deleted').')');
        if ($scoped) {
            $rows = array_map(fn ($s): array => [
                $where($s->tenantId), $s->namespace, (string) $s->scope, $s->key.(null === $this->settings->definitionOf($s) ? ' (not declared)' : ''), $s->value,
            ], $this->settings->scopedSettings($tenant, $namespace));
            $io->table(['Tenant', 'Namespace', 'Scope', 'Key', 'Value'], $rows);
        } else {
            $rows = array_map(static fn ($s): array => [
                $where($s->tenantId), $s->name, $s->type, SettingsAdministration::write($s->value), $s->active ? 'yes' : 'no',
            ], $this->settings->freeSettings($tenant));
            $io->table(['Tenant', 'Key', 'Type', 'Value', 'Active'], $rows);
        }

        return Command::SUCCESS;
    }
}
