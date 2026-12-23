<?php

declare(strict_types=1);

namespace App\Module\Portal\UI\Console;

use App\Module\Portal\Application\PortalSignups;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The portals' sign-ups whose link expired, never confirmed: deleted with the data and the
 * password hash they held. For the command's workspace; every workspace with workspace:run --all.
 */
#[AsCommand(name: 'portal:gc', description: 'Delete the portal sign-ups whose confirmation link expired')]
final class CollectPortalSignupsConsoleCommand
{
    public function __construct(private readonly PortalSignups $signups)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $io->success(\sprintf('%d expired sign-up(s) deleted.', $this->signups->collect()));

        return Command::SUCCESS;
    }
}
