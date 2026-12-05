<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Console;

use App\Module\Record\Domain\Repository\RecordActivityLog;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The records' activity is kept a while, then deleted. For the command's workspace; every
 * workspace with workspace:run --all.
 */
#[AsCommand(name: 'record-activity:gc', description: 'Delete the lines of the records\' activity older than the days they are kept')]
final class CollectRecordActivityConsoleCommand
{
    public function __construct(
        private readonly RecordActivityLog $activity,
        #[Autowire('%app.record_activity.keep_days%')]
        private readonly int $keepDays,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Keep the lines of the last days, instead of app.record_activity.keep_days')] ?int $days = null,
    ): int {
        $days ??= $this->keepDays;
        if ($days < 1) {
            $io->error('Keep the lines one day at least.');

            return Command::INVALID;
        }
        $deleted = $this->activity->deleteOlderThan(new \DateTimeImmutable(\sprintf('-%d days', $days)));
        $io->success(\sprintf('%d line(s) of the records\' activity older than %d days deleted.', $deleted, $days));

        return Command::SUCCESS;
    }
}
