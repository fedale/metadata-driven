<?php

declare(strict_types=1);

namespace App\Module\Block\UI\Console;

use App\Module\Block\Application\Layouts;
use App\Shared\SystemLog\SystemCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Puts the blocks of the workspace (--workspace, else the default one) back where the application
 * places them: the way out of a layout without a link to the admin.
 */
#[AsCommand(name: 'blocks:reset', description: 'Put the blocks of the workspace\'s pages back in the standard layout')]
#[SystemCommand]
final class ResetBlocksConsoleCommand
{
    public function __construct(private readonly Layouts $layouts)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $this->layouts->forgetAll();
        $io->success('The standard layout is back.');

        return Command::SUCCESS;
    }
}
