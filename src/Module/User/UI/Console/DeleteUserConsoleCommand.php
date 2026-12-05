<?php

declare(strict_types=1);

namespace App\Module\User\UI\Console;

use App\Module\User\Application\Deletion\AccountDeletion;
use App\Module\User\Contract\Exception\UserException;
use App\Shared\SystemLog\SystemCommand;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Deletes an account for good, as its owner can from the account page (docs/access.md, "Deleting
 * your account"), without its password: for a system admin. The same refusals (the only super admin
 * of a workspace, the only system admin). Without --force it says what it would do, and does nothing.
 */
#[AsCommand(name: 'user:delete', description: 'Delete an account for good, in every workspace (--force to do it)')]
#[SystemCommand]
final class DeleteUserConsoleCommand
{
    public function __construct(
        private readonly AccountDeletion $deletion,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The account\'s email')] string $email,
        #[Option('Delete it: without, nothing is done')] bool $force = false,
    ): int {
        if (!$force) {
            $io->warning(\sprintf('This deletes %s for good: its profile, photo, sessions, roles, notifications and personal API tokens in every workspace, and revokes the API keys it made. Run it again with --force to do it.', $email));

            return Command::SUCCESS;
        }
        try {
            $this->deletion->deleteByAdmin($email);
        } catch (UserException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
        $io->success(\sprintf('%s is deleted; an email tells the address.', $email));

        return Command::SUCCESS;
    }
}
