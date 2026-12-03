<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Workspace\Console;

use App\Shared\Infrastructure\Workspace\Domain\DomainState;
use App\Shared\Infrastructure\Workspace\Domain\WorkspaceDomains;
use App\Shared\Infrastructure\Workspace\WorkspaceRegistry;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Looks every workspace's TXT record up again, daily (cron): a pending domain published since
 * starts answering, a verified one whose record is gone starts its grace period
 * (WorkspaceDomains::GRACE_DAYS), and stops answering past it. Not a system command of the log:
 * it changes nobody's choice, and would add a line a day.
 */
#[AsCommand(name: 'workspace:domain:check', description: 'Look every workspace\'s TXT record up again (daily)')]
final class CheckWorkspaceDomainsConsoleCommand
{
    public function __construct(
        private readonly WorkspaceRegistry $workspaces,
        private readonly WorkspaceDomains $domains,
        private readonly ClockInterface $clock,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $rows = [];
        foreach ($this->domains->workspaceIds() as $id) {
            $workspace = $this->workspaces->byId($id);
            $domain = null === $workspace ? null : $this->domains->verify($workspace);
            if (null === $workspace || null === $domain) {
                continue;
            }
            $state = $domain->state($this->clock->now());
            $rows[] = [$workspace->slug, $domain->domain, $state->value, $domain->failingSince?->format('Y-m-d H:i') ?? ''];
        }
        if ([] === $rows) {
            $io->note('No workspace has a domain of its own.');

            return Command::SUCCESS;
        }
        $io->table(['Workspace', 'Domain', 'State', 'Failing since'], $rows);

        return \in_array(DomainState::Lapsed->value, array_column($rows, 2), true) ? Command::FAILURE : Command::SUCCESS;
    }
}
