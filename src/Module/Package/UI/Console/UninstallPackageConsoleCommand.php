<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Console;

use App\Module\Package\Application\Uninstall\PackageUninstaller;
use App\Module\Package\Application\Uninstall\UninstalledObject;
use App\Module\Package\Application\Uninstall\UninstallReport;
use App\Module\Package\Domain\Exception\UninstallRefused;
use App\Shared\Message\Message;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Uninstalls a package, once what goes with it is shown and its name typed back (or given to
 * --confirm, without a terminal). Irreversible: back the database up first.
 */
#[AsCommand(name: 'metadata:package:uninstall', description: 'Uninstall a package: everything it created and every record of its objects, all or nothing; irreversible')]
final class UninstallPackageConsoleCommand
{
    public function __construct(
        private readonly PackageUninstaller $uninstaller,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The package\'s name: vendor/name')] string $package,
        #[Option('Show what would be deleted, and what prevents it: nothing is changed')] bool $dryRun = false,
        #[Option('The name again, to confirm without a terminal')] ?string $confirm = null,
    ): int {
        try {
            $preview = $this->uninstaller->preview($package);
            $this->show($io, $preview);
            if ([] !== $preview->refusals) {
                throw new UninstallRefused($preview->refusals);
            }
            if ($dryRun) {
                $io->success(\sprintf('%s %s can be uninstalled. Dry run: nothing was changed.', $preview->name, $preview->version));

                return Command::SUCCESS;
            }
            $io->warning('All of this is deleted for good, the records included: only a backup of the database brings it back.');
            // Without a terminal, ask() answers null: not confirmed.
            $confirm ??= $io->ask('Type the package\'s name to confirm');
            if ($confirm !== $preview->name) {
                $io->error('Not confirmed: nothing was uninstalled.');

                return Command::FAILURE;
            }
            $report = $this->uninstaller->uninstall($package);
        } catch (UninstallRefused $e) {
            $io->error(1 === \count($e->reasons) ? 'The package cannot be uninstalled.' : \sprintf('The package cannot be uninstalled: %d reasons.', \count($e->reasons)));
            $io->listing(array_map(static fn (Message $reason): string => (string) $reason, $e->reasons));

            return Command::FAILURE;
        }

        $io->success(\sprintf('%s %s uninstalled, with %d record(s).', $report->name, $report->version, $report->records()));

        return Command::SUCCESS;
    }

    private function show(SymfonyStyle $io, UninstallReport $report): void
    {
        $io->section(\sprintf('%s %s: what goes', $report->name, $report->version));
        if ([] !== $report->objects) {
            $io->table(['Object', 'Records', 'Added or changed here', 'Fields added here'], array_map(static fn (UninstalledObject $object): array => [
                $object->name,
                $object->records ?? 'archived',
                null === $object->records ? '—' : $object->userRecords(),
                self::names($object->ownFields),
            ], $report->objects));
        }
        $io->definitionList(
            ['Forms' => self::names($report->forms)],
            ['Workflows' => self::names($report->workflows)],
            ['Dashboards' => self::names($report->dashboards)],
            ['Blocks' => self::names($report->blocks)],
            ['Navigation sections' => self::names($report->sections)],
            ['Roles' => self::names(array_map(
                static fn (string $role, array $assignees): string => [] === $assignees ? $role : \sprintf('%s (held by %d)', $role, \count($assignees)),
                array_keys($report->roles),
                $report->roles,
            ))],
        );
        if ([] !== $report->keptRoles) {
            $io->note(\sprintf('Roles changed here, which stay: %s. Installing the package again needs them renamed or deleted.', implode(', ', $report->keptRoles)));
        }
        if ($report->personalDashboards > 0) {
            $io->note(\sprintf('%d personal dashboard(s) of the members show its objects: they stay, with tiles that are not available.', $report->personalDashboards));
        }
        if ([] !== $report->unneededPackages) {
            $io->note(\sprintf('Installed for it, and required by no other package: %s. They stay: uninstall them too if you do not use them.', implode(', ', $report->unneededPackages)));
        }
    }

    /**
     * @param list<string> $names
     */
    private static function names(array $names): string
    {
        return [] === $names ? '—' : implode(', ', $names);
    }
}
