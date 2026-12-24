<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure;

use App\Shared\AppVersion;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prints the application's version. A system:* command: it works for no workspace.
 */
#[AsCommand(name: 'system:version', description: 'Print the application\'s version')]
final class VersionConsoleCommand
{
    public function __construct(private readonly AppVersion $version)
    {
    }

    public function __invoke(
        OutputInterface $output,
        #[Option('The number alone, without the commit')]
        bool $short = false,
    ): int {
        $output->writeln($short ? $this->version->number : (string) $this->version);

        return Command::SUCCESS;
    }
}
