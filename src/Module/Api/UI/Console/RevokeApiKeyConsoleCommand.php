<?php

declare(strict_types=1);

namespace App\Module\Api\UI\Console;

use App\Module\Api\Application\ApiKeyManager;
use App\Shared\SystemLog\SystemCommand;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Revokes an API key of the command's workspace: whatever uses it stops working at once.
 */
#[AsCommand(name: 'api:key:revoke', description: 'Revoke an API key of the workspace')]
#[SystemCommand]
final class RevokeApiKeyConsoleCommand
{
    public function __construct(
        private readonly ApiKeyManager $keys,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The key\'s id (api:key:list)')] string $id,
    ): int {
        $key = $this->keys->find($id);
        if (null === $key) {
            $io->error(\sprintf('No API key "%s" in this workspace.', $id));

            return Command::INVALID;
        }
        if (!$this->keys->revoke($id)) {
            $io->note(\sprintf('The key "%s" was revoked already.', $key->name));

            return Command::SUCCESS;
        }
        $io->success(\sprintf('The key "%s" was revoked.', $key->name));

        return Command::SUCCESS;
    }
}
