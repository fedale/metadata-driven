<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Console;

use App\Module\Package\Application\Samples\SampleLoader;
use App\Module\Package\Domain\Exception\SamplesRefused;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'metadata:package:samples:load', description: 'Load the sample records of an installed package, all or nothing')]
final class LoadSamplesConsoleCommand
{
    public function __construct(
        private readonly SampleLoader $loader,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The package\'s name: vendor/name')] string $package,
    ): int {
        try {
            $count = $this->loader->load($package);
        } catch (SamplesRefused $e) {
            $io->error('The sample records were not loaded.');
            $io->listing(array_map(strval(...), $e->reasons));

            return Command::FAILURE;
        }
        $io->success(\sprintf('%d sample record(s) of %s loaded. To take them away: metadata:package:samples:remove %s', $count, $package, $package));

        return Command::SUCCESS;
    }
}
