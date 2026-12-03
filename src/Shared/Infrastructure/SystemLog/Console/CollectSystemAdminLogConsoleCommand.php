<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\SystemLog\Console;

use App\Shared\Infrastructure\SystemLog\SystemAdminLogTable;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The system admins' log is kept a while (app.system_log.keep_days), then deleted from the table.
 * The rotated files keep their own count (config/packages/monolog.yaml). The log is the system's,
 * so this runs once, not per workspace.
 */
#[AsCommand(name: 'system-log:gc', description: 'Delete the lines of the system admins\' log older than the days they are kept')]
final class CollectSystemAdminLogConsoleCommand
{
    public function __construct(
        private readonly SystemAdminLogTable $table,
        #[Autowire('%app.system_log.keep_days%')]
        private readonly int $keepDays,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Keep the lines of the last days, instead of app.system_log.keep_days')] ?int $days = null,
    ): int {
        $days ??= $this->keepDays;
        if ($days < 1) {
            $io->error('Keep the log one day at least.');

            return Command::INVALID;
        }
        $deleted = $this->table->deleteOlderThan(new \DateTimeImmutable(\sprintf('-%d days', $days)));
        $io->success(\sprintf('%d line(s) of the system admins\' log older than %d days deleted.', $deleted, $days));

        return Command::SUCCESS;
    }
}
