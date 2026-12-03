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
 * Brings a deactivated account back (user:deactivate): it signs in again where it is a member, with
 * the roles it had.
 */
#[AsCommand(name: 'user:activate', description: 'Let a deactivated account sign in again')]
#[SystemCommand]
final class ActivateUserConsoleCommand
{
    public function __construct(
        private readonly UserManagerInterface $users,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('The account\'s email')] string $email): int
    {
        try {
            $activated = $this->users->activate($email);
        } catch (UserException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        $activated
            ? $io->success(\sprintf('%s is active again: it signs in where it is a member.', $email))
            : $io->note(\sprintf('%s is active already.', $email));

        return Command::SUCCESS;
    }
}
