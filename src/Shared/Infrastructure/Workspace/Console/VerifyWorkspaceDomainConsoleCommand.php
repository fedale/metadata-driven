<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Workspace\Console;

use App\Shared\Infrastructure\Workspace\Domain\DomainState;
use App\Shared\Infrastructure\Workspace\Domain\WorkspaceDomains;
use App\Shared\Infrastructure\Workspace\WorkspaceRegistry;
use App\Shared\SystemLog\SystemCommand;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Looks a workspace's TXT record up now: found, its domain answers.
 */
#[AsCommand(name: 'workspace:domain:verify', description: 'Look a workspace\'s TXT record up: found, its domain answers')]
#[SystemCommand]
final class VerifyWorkspaceDomainConsoleCommand
{
    public function __construct(
        private readonly WorkspaceRegistry $workspaces,
        private readonly WorkspaceDomains $domains,
        private readonly ClockInterface $clock,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The workspace\'s slug')] string $slug,
    ): int {
        $workspace = $this->workspaces->bySlug($slug);
        if (null === $workspace) {
            $io->error(\sprintf('There is no workspace "%s".', $slug));

            return Command::FAILURE;
        }
        $domain = $this->domains->verify($workspace);
        if (null === $domain) {
            $io->error(\sprintf('Workspace "%s" has no domain: workspace:domain:set gives it one.', $slug));

            return Command::FAILURE;
        }
        if (DomainState::Verified === $domain->state($this->clock->now())) {
            $io->success(\sprintf('Domain "%s" verified: workspace "%s" answers there.', $domain->domain, $slug));

            return Command::SUCCESS;
        }
        $io->error(\sprintf('No TXT record "%s" holding "%s" was found. DNS changes can take a while to spread: try again later.', $domain->recordName(), $domain->token));

        return Command::FAILURE;
    }
}
