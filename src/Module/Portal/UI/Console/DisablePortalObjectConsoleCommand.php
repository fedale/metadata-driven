<?php

declare(strict_types=1);

namespace App\Module\Portal\UI\Console;

use App\Module\Portal\Application\PortalObjects;
use App\Module\Portal\Domain\Exception\PortalRefused;
use App\Shared\SystemLog\SystemCommand;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'portal:object:disable', description: 'Stop the records of an object signing in to the portal (none may have access left)')]
#[SystemCommand]
final class DisablePortalObjectConsoleCommand
{
    public function __construct(
        private readonly PortalObjects $objects,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The object, by machine name')] string $object,
    ): int {
        if (null === $this->objects->find($object)) {
            $io->error(\sprintf('"%s" is no portal object.', $object));

            return Command::INVALID;
        }
        try {
            $this->objects->disable($object);
        } catch (PortalRefused $refused) {
            $io->error((string) $refused->text);

            return Command::FAILURE;
        }
        $io->success(\sprintf('The records of "%s" no longer sign in to the portal.', $object));

        return Command::SUCCESS;
    }
}
