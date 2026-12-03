<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Workspace\Console;

use App\Shared\Infrastructure\Workspace\Domain\InvalidDomain;
use App\Shared\Infrastructure\Workspace\Domain\WorkspaceDomains;
use App\Shared\Infrastructure\Workspace\WorkspaceRegistry;
use App\Shared\SystemLog\SystemCommand;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Gives a workspace a domain of its own, and prints the TXT record that proves it: the domain
 * answers once workspace:domain:verify finds the record.
 */
#[AsCommand(name: 'workspace:domain:set', description: 'Give a workspace a domain of its own, and print the TXT record that proves it')]
#[SystemCommand]
final class SetWorkspaceDomainConsoleCommand
{
    public function __construct(
        private readonly WorkspaceRegistry $workspaces,
        private readonly WorkspaceDomains $domains,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The workspace\'s slug')] string $slug,
        #[Argument('The domain, e.g. crm.acme.com')] string $domain,
    ): int {
        $workspace = $this->workspaces->bySlug($slug);
        if (null === $workspace) {
            $io->error(\sprintf('There is no workspace "%s".', $slug));

            return Command::FAILURE;
        }
        try {
            $set = $this->domains->set($workspace, $domain);
        } catch (InvalidDomain $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }
        $io->success(\sprintf('Domain "%s" set for workspace "%s". It answers once verified.', $set->domain, $slug));
        $io->text([
            'Publish this TXT record in the domain\'s DNS:',
            '',
            \sprintf('    %s  TXT  "%s"', $set->recordName(), $set->token),
            '',
            'point the domain at this server (a CNAME to its base host, or its address),',
            \sprintf('then run: workspace:domain:verify %s', $slug),
        ]);

        return Command::SUCCESS;
    }
}
