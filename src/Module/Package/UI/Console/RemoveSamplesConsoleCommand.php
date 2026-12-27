<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Console;

use App\Module\Package\Application\Samples\SampleObject;
use App\Module\Package\Application\Samples\SampleRemover;
use App\Module\Package\Application\Samples\SamplesReport;
use App\Module\Package\Domain\Exception\SamplesRefused;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Removes the samples of a package. Those nobody changed can be loaded again, so nothing is
 * asked; --all may take records of the user's along: the package's name is typed back.
 */
#[AsCommand(name: 'metadata:package:samples:remove', description: 'Remove the sample records of a package: those not changed here, or all of them')]
final class RemoveSamplesConsoleCommand
{
    public function __construct(
        private readonly SampleRemover $remover,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The package\'s name: vendor/name')] string $package,
        #[Option('Remove those changed here too, with what the delete rules take along; irreversible')] bool $all = false,
        #[Option('Show what would be removed: nothing is changed')] bool $dryRun = false,
        #[Option('The name again, to confirm --all without a terminal')] ?string $confirm = null,
    ): int {
        try {
            $preview = $this->remover->preview($package, $all);
            $this->show($io, $preview);
            if ($dryRun) {
                $io->success(\sprintf('%d sample record(s) would be removed. Dry run: nothing was changed.', $preview->removed()));

                return Command::SUCCESS;
            }
            if ($all) {
                $io->warning('All of this is deleted for good: only a backup of the database brings it back.');
                // Without a terminal, ask() answers null: not confirmed.
                $confirm ??= $io->ask('Type the package\'s name to confirm');
                if ($confirm !== $preview->name) {
                    $io->error('Not confirmed: nothing was removed.');

                    return Command::FAILURE;
                }
            }
            $report = $this->remover->remove($package, $all);
        } catch (SamplesRefused $e) {
            $io->error('The sample records were not removed.');
            $io->listing(array_map(strval(...), $e->reasons));

            return Command::FAILURE;
        }
        $io->success(\sprintf('%d sample record(s) of %s removed, %d kept.', $report->removed(), $report->name, $report->kept()));

        return Command::SUCCESS;
    }

    private function show(SymfonyStyle $io, SamplesReport $report): void
    {
        $io->section(\sprintf('%s %s: its sample records', $report->name, $report->version));
        $io->table(
            ['Object', 'Go', 'Stay: changed here', 'Stay: a record that stays points at them', 'Other records deleted', 'Other records losing a reference'],
            array_map(static fn (SampleObject $object): array => [$object->name, $object->removed, $object->changed, $object->held, $object->deleted, $object->emptied], $report->objects),
        );
        if ($report->archived > 0) {
            $io->note(\sprintf('%d more, of objects archived here, stay.', $report->archived));
        }
    }
}
