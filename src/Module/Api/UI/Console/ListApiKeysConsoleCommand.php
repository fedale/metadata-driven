<?php

declare(strict_types=1);

namespace App\Module\Api\UI\Console;

use App\Module\Api\Application\ApiKeyManager;
use App\Module\Api\Domain\ApiKey;
use Psr\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The API keys of the command's workspace, newest first, the revoked ones included.
 */
#[AsCommand(name: 'api:key:list', description: 'List the API keys of the workspace, and its members\' personal tokens')]
final class ListApiKeysConsoleCommand
{
    public function __construct(
        private readonly ApiKeyManager $keys,
        private readonly ClockInterface $clock,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $keys = $this->keys->all();
        if ([] === $keys) {
            $io->note('No API key in this workspace.');

            return Command::SUCCESS;
        }
        $now = $this->clock->now();
        $io->table(
            ['Id', 'Name', 'Role', 'Key', 'Made', 'Expires', 'Last used', 'Status'],
            array_map(static fn (ApiKey $key): array => [
                $key->id,
                $key->name,
                $key->role ?? \sprintf('personal token of %s (%s%s)', $key->owner, $key->scope->value, $key->messages ? ', messages' : ''),
                $key->shownToken(),
                $key->createdAt->format('Y-m-d H:i').' · '.($key->createdBy ?? 'command line'),
                $key->expiresAt?->format('Y-m-d H:i') ?? 'never',
                null === $key->lastUsedAt ? '—' : $key->lastUsedAt->format('Y-m-d H:i').(null === $key->lastUsedIp ? '' : ' · '.$key->lastUsedIp),
                $key->status($now)->value,
            ], $keys),
        );

        return Command::SUCCESS;
    }
}
