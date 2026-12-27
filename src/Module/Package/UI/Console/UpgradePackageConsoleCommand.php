<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Console;

use App\Module\Package\Application\Source\PackageLocator;
use App\Module\Package\Application\Upgrade\PackageUpgrader;
use App\Module\Package\Application\Upgrade\Strategy;
use App\Module\Package\Domain\Exception\PackageSourceFailed;
use App\Module\Package\Domain\Exception\UpgradeRefused;
use Fedale\PackageFormat\InvalidPackage;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'metadata:package:upgrade', description: 'Upgrade an installed package to a new version: only what it changed, what this instance changed kept')]
final class UpgradePackageConsoleCommand
{
    public function __construct(
        private readonly PackageLocator $locator,
        private readonly PackageUpgrader $upgrader,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The directory of the new version, or its name in an index: vendor/name (the newest version), vendor/name@2.0.0')] string $package,
        #[Option('For an item both changed: keep (this instance\'s version) or overwrite (the new one)')] ?string $strategy = null,
        #[Option('Go through the whole upgrade, then roll it back: nothing is changed')] bool $dryRun = false,
        #[Option('The index to download it from, by name; default: the one it was installed from')] ?string $repo = null,
    ): int {
        $chosen = null === $strategy ? null : Strategy::tryFrom($strategy);
        if (null !== $strategy && null === $chosen) {
            $io->error('--strategy is keep or overwrite.');

            return Command::FAILURE;
        }
        try {
            $opened = $this->locator->open($package, $repo);
            try {
                $report = $this->upgrader->upgrade($opened->package, $opened->source, $chosen, $dryRun);
            } finally {
                $this->locator->close($opened);
            }
        } catch (PackageSourceFailed $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        } catch (InvalidPackage $e) {
            $io->error(\sprintf('The package is invalid: %d problem(s).', \count($e->problems)));
            $io->listing(array_map(strval(...), $e->problems));

            return Command::FAILURE;
        } catch (UpgradeRefused $e) {
            $io->error($e->conflicts
                ? 'Both the new version and this instance changed these items: choose with --strategy=keep or --strategy=overwrite.'
                : 'The package cannot be upgraded.');
            $io->listing($e->reasons);

            return Command::FAILURE;
        }

        if ([] === $report->applied) {
            $io->text('Nothing to change: this instance already has everything the new version brings.');
        } else {
            $io->listing($report->applied);
        }
        if ([] !== $report->kept) {
            $io->section('Kept as they are here (--strategy=keep)');
            $io->listing($report->kept);
        }
        if ($report->samples > 0) {
            $io->text(\sprintf('This version has %d sample records, which an upgrade does not load: metadata:package:samples:load %s does.', $report->samples, $report->name));
        }
        $io->success($report->dryRun
            ? \sprintf('%s can be upgraded from %s to %s. Dry run: nothing was changed.', $report->name, $report->from, $report->to)
            : \sprintf('%s upgraded from %s to %s.', $report->name, $report->from, $report->to));

        return Command::SUCCESS;
    }
}
