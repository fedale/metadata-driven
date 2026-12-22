<?php

declare(strict_types=1);

namespace App\Module\Portal\UI\Console;

use App\Module\Portal\Application\PortalAccess;
use App\Module\Portal\Application\PortalObjects;
use App\Module\Portal\Domain\Model\PortalIdentity;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'portal:identity:list', description: 'List the portal objects of the workspace and the identities that sign in to its portal')]
final class ListPortalIdentitiesConsoleCommand
{
    public function __construct(
        private readonly PortalAccess $access,
        private readonly PortalObjects $objects,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Only the identities of this object')] ?string $object = null,
    ): int {
        $objects = $this->objects->all();
        if ([] === $objects) {
            $io->writeln('No object of the workspace signs in to the portal (portal:object:enable).');

            return Command::SUCCESS;
        }
        $io->table(['Portal object', 'Email field'], array_map(
            static fn ($portalObject): array => [$portalObject->object, $portalObject->emailField ?? '(none: choose one)'],
            array_values($objects),
        ));
        $identities = $this->access->all($object);
        if ([] === $identities) {
            $io->writeln('No identity yet.');

            return Command::SUCCESS;
        }
        $io->table(['Email', 'Status', 'Object', 'Record', 'Verified', 'Last sign-in'], array_map(
            static fn (PortalIdentity $identity): array => [
                $identity->email(),
                $identity->status()->value,
                $identity->object,
                $identity->recordId,
                null === $identity->emailVerifiedAt() ? 'no' : 'yes',
                $identity->lastLoginAt()?->format('Y-m-d H:i') ?? 'never',
            ],
            $identities,
        ));

        return Command::SUCCESS;
    }
}
