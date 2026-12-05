<?php

declare(strict_types=1);

namespace App\Module\Api\UI\Console;

use App\Module\Api\Application\ApiKeyManager;
use App\Shared\SystemLog\SystemCommand;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * An API key for the command's workspace (docs/api.md), its token printed once. Made by the
 * installation's operator: any role of the workspace, kept as long as the role exists.
 */
#[AsCommand(name: 'api:key:create', description: 'Make an API key acting as a role of the workspace, and print its token once')]
#[SystemCommand]
final class CreateApiKeyConsoleCommand
{
    public function __construct(
        private readonly ApiKeyManager $keys,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('What the key is for, e.g. "Shop sync"')] string $name,
        #[Argument('The role it acts as')] string $role,
        #[Option('Days until it expires; never without')] ?int $expires = null,
    ): int {
        try {
            $issued = $this->keys->create($name, $role, $expires, null);
        } catch (\InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }
        $io->success(\sprintf('The key "%s" (%s) acts as %s%s.', $issued->key->name, $issued->key->id, $issued->key->role, null === $issued->key->expiresAt ? '' : ', until '.$issued->key->expiresAt->format('Y-m-d H:i')));
        $io->writeln('Its token, shown this once:');
        $io->writeln($issued->token);

        return Command::SUCCESS;
    }
}
