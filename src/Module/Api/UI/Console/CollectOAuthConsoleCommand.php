<?php

declare(strict_types=1);

namespace App\Module\Api\UI\Console;

use App\Module\Api\Application\OAuth\OAuthApps;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The expired authorization codes and tokens of the applications deleted, and the applications
 * that came by themselves (registered themselves, or known by their metadata's address) left
 * unused for app.oauth.unused_client_days, holding no token. For the command's workspace; every
 * workspace with workspace:run --all.
 */
#[AsCommand(name: 'oauth:gc', description: 'Delete the expired OAuth codes and tokens, and the unused applications that came by themselves')]
final class CollectOAuthConsoleCommand
{
    public function __construct(
        private readonly OAuthApps $apps,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $collected = $this->apps->collect();
        $io->success(\sprintf('%d expired code(s) and token(s), %d unused application(s) deleted.', $collected['tokens'], $collected['clients']));

        return Command::SUCCESS;
    }
}
