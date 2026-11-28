<?php

declare(strict_types=1);

namespace App\Module\User\UI\Console;

use App\Module\User\Application\Session\UserSessions;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The sessions' records are kept a while once revoked or past their lifetime, then deleted; so are
 * the "keep me signed in" tokens whose cookies have expired. For every workspace at once: the
 * sessions are global, like the accounts.
 */
#[AsCommand(name: 'user:sessions:gc', description: 'Delete the sessions ended longer ago than the days they are kept, and the expired "keep me signed in" tokens')]
final class CollectSessionsConsoleCommand
{
    public function __construct(
        private readonly UserSessions $sessions,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Keep the sessions ended in the last days, instead of app.session.keep_days')] ?int $days = null,
    ): int {
        if (null !== $days && $days < 1) {
            $io->error('Keep the sessions one day at least.');

            return Command::INVALID;
        }
        [$sessions, $tokens] = $this->sessions->collect($days);
        $io->success(\sprintf('%d session(s) and %d expired "keep me signed in" token(s) deleted.', $sessions, $tokens));

        return Command::SUCCESS;
    }
}
