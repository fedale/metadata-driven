<?php

declare(strict_types=1);

namespace App\Module\Portal\UI\Console;

use App\Module\Portal\Application\PortalObjects;
use App\Module\Portal\Domain\Exception\PortalRefused;
use App\Shared\SystemLog\SystemCommand;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'portal:object:enable', description: 'Let the records of an object sign in to its portal, or change its email and login fields')]
#[SystemCommand]
final class EnablePortalObjectConsoleCommand
{
    public function __construct(
        private readonly PortalObjects $objects,
    ) {
    }

    /**
     * @param list<string> $loginField
     */
    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The object, by machine name')] string $object,
        #[Argument('Its email field the identities take their address from')] string $emailField,
        #[Option('A field its people sign in with, repeatable (default: the email field)')] array $loginField = [],
    ): int {
        try {
            $portalObject = $this->objects->enable($object, $emailField, $loginField);
        } catch (PortalRefused $refused) {
            $io->error((string) $refused->text);

            return Command::INVALID;
        }
        $io->success(\sprintf('The records of "%s" may sign in to their portal, /portal/%s/login, with their %s.', $object, $object, implode(', ', $portalObject->signInFields())));

        return Command::SUCCESS;
    }
}
