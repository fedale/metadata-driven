<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Console;

use App\Module\Admin\Application\WorkspaceReset;
use App\Shared\SystemLog\SystemCommand;
use App\Shared\Workspace\WorkspaceAdministration;
use App\Shared\Workspace\Workspaces;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Empties a workspace and keeps it (docs/internal/workspace-reset-plan.md), once what it holds is
 * shown and its slug typed back (or given to --confirm, without a terminal). Irreversible: back
 * the database up first.
 */
#[AsCommand(name: 'workspace:reset', description: 'Empty a workspace of its records, metadata, roles, packages, workflows, API keys and files, and keep it: irreversible')]
#[SystemCommand]
final class ResetWorkspaceConsoleCommand
{
    public function __construct(
        private readonly Workspaces $workspaces,
        private readonly WorkspaceAdministration $administration,
        private readonly WorkspaceReset $reset,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The workspace\'s slug')] string $slug,
        #[Option('The slug again, to confirm without a terminal')] ?string $confirm = null,
        #[Option('Run the system admin\'s workflows on workspace_created again, once it is empty')] bool $reprovision = false,
    ): int {
        $workspace = $this->workspaces->bySlug($slug);
        if (null === $workspace) {
            $io->error(\sprintf('There is no workspace "%s".', $slug));

            return Command::FAILURE;
        }

        $contents = $this->administration->contents($workspace);
        $io->table(['What', 'Count'], array_map(
            static fn (string $what, int $count): array => [str_replace('_', ' ', $what), $count],
            array_keys($contents->toArray()),
            $contents->toArray(),
        ));
        $io->warning(\sprintf(
            'Workspace "%s" will be emptied: the above, its permissions, forms, views, navigation, record history, imports and notifications go, for good. '
            .'It keeps its members (the super admins with their role, the others with none), its domain, settings, branding and package indexes.',
            $slug,
        ));
        // Without a terminal, ask() answers null: not confirmed.
        $confirm ??= $io->ask('Type its slug to confirm');
        if ($confirm !== $slug) {
            $io->error('Not confirmed: nothing was reset.');

            return Command::FAILURE;
        }

        $result = $this->reset->reset($workspace, $reprovision);
        $io->success(\sprintf('Workspace "%s" reset. The bytes of its files are deleted.', $slug));
        if ([] !== $result['super_admins']) {
            $io->writeln(\sprintf('Super admins: %s', implode(', ', $result['super_admins'])));
        }
        if ([] !== $result['invitations_revoked']) {
            $io->writeln(\sprintf('Invitations revoked: %s', implode(', ', $result['invitations_revoked'])));
        }
        if ($reprovision) {
            $io->writeln('The workflows on workspace_created run on it once the command is done.');
        }

        return Command::SUCCESS;
    }
}
