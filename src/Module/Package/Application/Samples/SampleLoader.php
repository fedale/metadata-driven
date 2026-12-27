<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Samples;

use App\Module\Package\Application\OperationMonitor;
use App\Module\Package\Application\PackageExporter;
use App\Module\Package\Application\PackageNames;
use App\Module\Package\Application\RequiredPackages;
use App\Module\Package\Application\SampleRecords;
use App\Module\Package\Application\SeedWriter;
use App\Module\Package\Application\Uninstall\LockTimeout;
use App\Module\Package\Application\Upgrade\CurrentNames;
use App\Module\Package\Application\Upgrade\SeedFingerprints;
use App\Module\Package\Application\Upgrade\Snapshot;
use App\Module\Package\Domain\Exception\InstallRefused;
use App\Module\Package\Domain\Exception\SamplesRefused;
use App\Module\Package\Domain\Model\PackageInstallation;
use App\Module\Package\Domain\Repository\PackageInstallationRepository;
use App\Module\Package\Domain\Repository\PersistenceReset;
use App\Module\Record\Contract\DeletedRecordsInterface;
use App\Module\Record\Contract\Dto\RecordActivityPath;
use App\Module\Record\Contract\Dto\RecordActivitySource;
use App\Module\Record\Contract\RecordActivityScopeInterface;
use App\Module\Record\Contract\WholeRecordsInterface;
use App\Shared\Transaction\TransactionRunner;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\FieldTypes\FieldTypeCatalog;
use Fedale\PackageFormat\Package;

/**
 * Loads the sample records of a package already installed: whoever installed it did not ask for
 * them, or removed them, or a later version brought them. They come from the installation's
 * snapshot, which keeps the records of every seed: the package is not needed again. The objects
 * and fields renamed here are followed, as an upgrade does.
 */
final class SampleLoader
{
    public function __construct(
        private readonly PackageInstallationRepository $installations,
        private readonly PackageExporter $exporter,
        private readonly RequiredPackages $required,
        private readonly SampleRecords $samples,
        private readonly SeedWriter $seeds,
        private readonly SeedFingerprints $fingerprints,
        private readonly FieldTypeCatalog $fieldTypes,
        private readonly WholeRecordsInterface $whole,
        private readonly DeletedRecordsInterface $deleted,
        private readonly RecordActivityScopeInterface $activity,
        private readonly TransactionRunner $transactions,
        private readonly PersistenceReset $persistence,
        private readonly LockTimeout $locks,
        private readonly OperationMonitor $monitor,
    ) {
    }

    /**
     * All of them, or none.
     *
     * @return int how many
     *
     * @throws SamplesRefused nothing was changed
     */
    public function load(string $name): int
    {
        try {
            return $this->transactions->run(function () use ($name): int {
                $this->locks->limit();
                $this->monitor->package($name);
                $installation = $this->installations->lockByName($name) ?? throw SamplesRefused::notInstalled($name);
                $source = new RecordActivitySource(RecordActivityPath::Package, $name, $name.' '.$installation->getVersion());

                return $this->activity->within($source, fn (): int => $this->write($installation));
            });
        } catch (InstallRefused $e) {
            $this->persistence->reset();

            throw new SamplesRefused($e->reasons, $e);
        } catch (\Throwable $e) {
            // Rolled back: the installation must be read again.
            $this->persistence->reset();

            throw $this->locks->isCauseOf($e) ? SamplesRefused::busy($e) : $e;
        }
    }

    private function write(PackageInstallation $installation): int
    {
        $name = $installation->getName();
        $package = Snapshot::toPackage($installation->getSnapshot());
        if ([] === SampleRecords::seeds($package)) {
            throw SamplesRefused::none($name, $installation->getVersion());
        }
        $owned = $this->exporter->ownedState($name);
        [$loaded, $unseen] = $this->loaded($installation, $owned);
        if ($loaded) {
            throw SamplesRefused::alreadyLoaded($name);
        }

        $requires = $this->required->installed($package);
        $items = $this->required->items(array_map(static fn (Package $requirement): string => $requirement->name(), $requires));
        $names = new CurrentNames($this->fieldTypes);
        $names->learn($owned);
        $gone = [];
        foreach (SampleRecords::seeds($package) as $seed) {
            $object = \is_string($seed->spec['object'] ?? null) ? $seed->spec['object'] : '';
            if (!$names->hasObject($object)) {
                $gone[] = $object;
            }
        }
        if ([] !== $gone) {
            throw SamplesRefused::objectsGone($gone);
        }
        $names->learnRequired($items);

        $keys = $this->fingerprints->keys($package, $names) + $this->required->records($package, $requires, $items);
        $written = $this->seeds->writeSamples($package, new PackageNames($package, $items), $keys, $names);
        $this->monitor->phase(OperationMonitor::FINISHING);
        $installation->setSamples($this->samples->remember($owned, $written->ids) + $unseen);
        $this->installations->save($installation);

        return $written->count;
    }

    /**
     * Whether a sample loaded before is still here (none is, when the user deleted them all one by
     * one), and those nobody can tell of: their object is archived.
     *
     * @return array{bool, array<string, array<string, array{id: string, prints: array<string, string>}>>}
     */
    private function loaded(PackageInstallation $installation, Package $owned): array
    {
        $names = [];
        foreach ($owned->documentsOf(DocumentKind::Object) as $object) {
            $names[$object->id] = \is_string($object->spec['name'] ?? null) ? $object->spec['name'] : throw new \LogicException('An object has a name.');
        }
        $loaded = $installation->getSamples() ?? [];
        $known = array_intersect_key($loaded, $names);
        foreach ($known as $objectId => $samples) {
            foreach ($samples as $sample) {
                if (null !== $this->whole->find($names[$objectId], $sample['id'])) {
                    return [true, []];
                }
            }
        }
        // Deleted one by one, they still hold their unique values.
        foreach ($known as $objectId => $samples) {
            foreach ($samples as $sample) {
                $this->deleted->releaseUniqueValues($names[$objectId], $sample['id']);
            }
        }

        return [false, array_diff_key($loaded, $names)];
    }
}
