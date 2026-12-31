<?php

declare(strict_types=1);

namespace App\Module\User\UI\Console;

use App\Module\User\Contract\Exception\UserException;
use App\Module\User\Contract\UserManagerInterface;
use App\Shared\SystemLog\SystemCommand;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Gives an account a new password without its old one: for the only administrator of an
 * installation that sends no email, whom "Forgot your password?" can't help.
 */
#[AsCommand(name: 'user:password', description: 'Give an account a new password (a forgotten one, where no email arrives)')]
#[SystemCommand]
final class ReplacePasswordConsoleCommand
{
    public function __construct(
        private readonly UserManagerInterface $users,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The account\'s email')] string $email,
        #[Option('Password (asked, hidden, when omitted; avoid it in shared shells)')] ?string $password = null,
        #[Option('It must be changed at the next sign-in')] bool $mustChange = false,
    ): int {
        $password ??= $io->askHidden('New password');
        if (!\is_string($password)) {
            $io->error('A password is required.');

            return Command::INVALID;
        }

        try {
            $email = $this->users->replacePassword($email, $password, $mustChange);
        } catch (UserException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        $io->success(\sprintf('%s has a new password: its sessions end, and its passkeys are removed.', $email));

        return Command::SUCCESS;
    }
}
