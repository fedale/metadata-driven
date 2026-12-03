<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Workspace\Console;

use App\Shared\Infrastructure\Workspace\Domain\WorkspaceDomains;
use App\Shared\Infrastructure\Workspace\WorkspaceRegistry;
use App\Shared\SystemLog\SystemCommand;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Takes a workspace's domain away: its subdomain answers again, without redirecting.
 */
#[AsCommand(name: 'workspace:domain:remove', description: 'Take a workspace\'s domain away: its subdomain answers again')]
#[SystemCommand]
final class RemoveWorkspaceDomainConsoleCommand
{
    public function __construct(
        private readonly WorkspaceRegistry $workspaces,
        private readonly WorkspaceDomains $domains,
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
        if (!$this->domains->remove($workspace)) {
            $io->note(\sprintf('Workspace "%s" had no domain.', $slug));

            return Command::SUCCESS;
        }
        $io->success(\sprintf('Workspace "%s" has no domain of its own any more.', $slug));

        return Command::SUCCESS;
    }
}
