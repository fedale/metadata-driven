<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Session\Console;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

/**
 * Deletes the expired PHP sessions kept in the database (SESSION_DSN=postgres). PHP would do it on
 * its own now and then (session.gc_probability), but Debian and Ubuntu turn that off and clean their
 * session directory from cron instead, which knows nothing of the table. In Redis the sessions
 * expire on their own; in files, the system's cron (or PHP) removes them: nothing to do there.
 */
#[AsCommand(name: 'session:gc', description: 'Delete the expired PHP sessions kept in the database (SESSION_DSN=postgres)')]
final class CollectPhpSessionsConsoleCommand
{
    public function __construct(
        #[Autowire(service: 'app.session.handler')]
        private readonly \SessionHandlerInterface $handler,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        if (!$this->handler instanceof PdoSessionHandler) {
            $io->note('The PHP sessions are not kept in the database (SESSION_DSN): nothing to delete.');

            return Command::SUCCESS;
        }
        // PdoSessionHandler deletes in close() what gc() asked for, on the connection open() made.
        $this->handler->open('', 'session_gc');
        $this->handler->gc((int) \ini_get('session.gc_maxlifetime'));
        $this->handler->close();
        $io->success('The expired PHP sessions are deleted.');

        return Command::SUCCESS;
    }
}
