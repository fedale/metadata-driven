<?php

declare(strict_types=1);

namespace App\Module\Portal\UI\Console;

use App\Module\Portal\Application\PortalAccess;
use App\Shared\SystemLog\SystemCommand;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'portal:identity:deactivate', description: 'Stop a portal identity signing in, or let it again with --activate')]
#[SystemCommand]
final class DeactivatePortalIdentityConsoleCommand
{
    public function __construct(
        private readonly PortalAccess $access,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The portal object, by machine name')] string $object,
        #[Argument('The email of its identity')] string $email,
        #[Option('Activate it again instead')] bool $activate = false,
    ): int {
        $identity = $this->access->byEmail($object, $email);
        if (null === $identity) {
            $io->error(\sprintf('No portal identity of "%s" has the email %s.', $object, $email));

            return Command::INVALID;
        }
        if ($activate) {
            $this->access->activate($identity);
            $io->success(\sprintf('%s may sign in to the portal again.', $identity->email()));
        } else {
            $this->access->deactivate($identity);
            $io->success(\sprintf('%s may no longer sign in to the portal.', $identity->email()));
        }

        return Command::SUCCESS;
    }
}
