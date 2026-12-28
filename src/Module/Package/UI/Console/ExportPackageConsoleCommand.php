<?php

declare(strict_types=1);

namespace App\Module\Package\UI\Console;

use App\Module\Metadata\Contract\Exception\MetadataException;
use App\Module\Package\Application\Command\ExportPackageCommand;
use App\Module\Package\Application\PackageExporter;
use App\Module\Package\Application\Upgrade\Snapshot;
use App\Module\Package\Contract\Exception\PackageException;
use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\PackageDirectory;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'metadata:package:export', description: 'Write objects, their fields and views, forms and their translations, workflows, roles, dashboards, blocks and navigation sections as a package')]
final class ExportPackageConsoleCommand
{
    public function __construct(
        private readonly PackageExporter $exporter,
        private readonly PackageDirectory $directories,
    ) {
    }

    /**
     * @param list<string> $object
     * @param list<string> $form
     * @param list<string> $seed
     * @param list<string> $workflow
     * @param list<string> $role
     * @param list<string> $section
     * @param list<string> $dashboard
     * @param list<string> $sample
     * @param list<string> $block
     */
    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The package\'s name, vendor/name (e.g. acme/shop)')] string $name,
        #[Argument('Its version, major.minor.patch (e.g. 1.0.0)')] string $release,
        #[Argument('A new or empty directory to write it into')] string $directory,
        #[Option('An object to export, with its fields and views (repeatable)')] array $object = [],
        #[Option('A form to export; its objects must be exported too, or belong to another installed package (repeatable)')] array $form = [],
        #[Option('The title of the package; default: from its name')] ?string $label = null,
        #[Option('A line about what it is for')] ?string $description = null,
        #[Option('Its license, an SPDX identifier (e.g. MIT)')] string $license = 'proprietary',
        #[Option('Export the records of an object as a seed: object, or object:key to name its key field (repeatable)')] array $seed = [],
        #[Option('A workflow to export, by name, as its draft reads (else its active version); installed as a draft (repeatable)')] array $workflow = [],
        #[Option('A role to export, by name: every right it gives must be on an exported item or one of another installed package (repeatable)')] array $role = [],
        #[Option('A navigation section to export, by name: everything it lists must be exported or of another installed package (repeatable)')] array $section = [],
        #[Option('A dashboard to export, by name: every object and role it names must be exported or of another installed package (repeatable)')] array $dashboard = [],
        #[Option('Export the records of an object as samples, loaded only if whoever installs asks for them; its files are left out (repeatable)')] array $sample = [],
        #[Option('A block to export, by name: what it opens, places and is seen by must be exported or of another installed package (repeatable)')] array $block = [],
    ): int {
        $seeds = [];
        foreach ($seed as $option) {
            [$objectName, $key] = array_pad(explode(':', $option, 2), 2, null);
            $seeds[$objectName] = '' === $key ? null : $key;
        }
        try {
            $package = $this->exporter->export(new ExportPackageCommand($name, $release, $object, $form, $label, $description, $license, $seeds, $workflow, $role, $section, $dashboard, $sample, $block));
            $this->directories->write($package, $directory);
        } catch (PackageException|MetadataException|\RuntimeException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $io->success(\sprintf('Package %s %s written to %s.', $package->name(), $package->version(), $directory));
        $io->listing(array_map(static fn (Document $document): string => $document->path, [$package->manifest, ...$package->documents]));
        $requires = Snapshot::requirementsOf(\is_array($package->manifest->spec['requires'] ?? null) ? $package->manifest->spec['requires'] : []);
        if ([] !== $requires) {
            // Pointing at another package's objects made it require that package: worth saying.
            $io->note(\sprintf('It requires %s.', implode(', ', array_map(static fn (string $name, string $constraint): string => $name.' '.$constraint, array_keys($requires), $requires))));
        }

        return Command::SUCCESS;
    }
}
