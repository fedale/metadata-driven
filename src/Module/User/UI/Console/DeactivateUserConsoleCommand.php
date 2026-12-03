<?php

declare(strict_types=1);

namespace App\Module\User\UI\Console;

use App\Module\User\Contract\Exception\UserException;
use App\Module\User\Contract\UserManagerInterface;
use App\Shared\SystemLog\SystemCommand;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Deactivates an account everywhere, as the system console does from a workspace's members: it
 * signs in to no workspace and not to the console, and its sessions end. Nothing of it is deleted
 * (user:delete does that): user:activate brings it back.
 */
#[AsCommand(name: 'user:deactivate', description: 'Stop an account from signing in anywhere; its data stays')]
#[SystemCommand]
final class DeactivateUserConsoleCommand
{
    public function __construct(
        private readonly UserManagerInterface $users,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('The account\'s email')] string $email): int
    {
        try {
            $deactivated = $this->users->deactivate($email);
        } catch (UserException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        $deactivated
            ? $io->success(\sprintf('%s is deactivated: its sessions end, and it signs in nowhere until user:activate.', $email))
            : $io->note(\sprintf('%s is deactivated already.', $email));

        return Command::SUCCESS;
    }
}
