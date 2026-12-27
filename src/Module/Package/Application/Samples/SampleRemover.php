<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Samples;

use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Metadata\Contract\StableMetadataInterface;
use App\Module\Package\Application\OperationMonitor;
use App\Module\Package\Application\PackageExporter;
use App\Module\Package\Application\SampleRecords;
use App\Module\Package\Application\Uninstall\LockTimeout;
use App\Module\Package\Domain\Exception\SamplesRefused;
use App\Module\Package\Domain\Model\ItemKind;
use App\Module\Package\Domain\Model\PackageInstallation;
use App\Module\Package\Domain\Repository\PackageInstallationRepository;
use App\Module\Package\Domain\Repository\PackageItemRepository;
use App\Module\Package\Domain\Repository\PersistenceReset;
use App\Module\Record\Contract\DeletedRecordsInterface;
use App\Module\Record\Contract\Dto\RecordActivityPath;
use App\Module\Record\Contract\Dto\RecordActivitySource;
use App\Module\Record\Contract\Exception\RecordDeleteRestricted;
use App\Module\Record\Contract\RecordActivityScopeInterface;
use App\Module\Record\Contract\RecordEventScopeInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Record\Contract\WholeRecordsInterface;
use App\Shared\Message\Message;
use App\Shared\Transaction\TransactionRunner;
use Fedale\PackageFormat\DocumentKind;

/**
 * Takes away the sample records an installed package loaded, in one of two ways:
 *
 * - those nobody changed (the default): a sample stays when it was changed, or when a record that
 *   stays points at it; what it points at then stays too, and so on. No other record is touched.
 * - all of them: the delete rule of each relation applies, as for any delete, so that the records
 *   pointing at a sample are deleted with it or lose the reference. A sample a "restrict" relation
 *   holds stays.
 *
 * The samples are known by id (PackageInstallation::getSamples()): a record that looks like one
 * is never taken for it. Those that stay remain known, for the next removal; those that go leave
 * their unique values free, so that they can be loaded again.
 */
final class SampleRemover
{
    public function __construct(
        private readonly PackageInstallationRepository $installations,
        private readonly PackageItemRepository $items,
        private readonly PackageExporter $exporter,
        private readonly MetadataRegistryInterface $registry,
        private readonly StableMetadataInterface $stable,
        private readonly WholeRecordsInterface $whole,
        private readonly RecordManagerInterface $records,
        private readonly DeletedRecordsInterface $deleted,
        private readonly RecordEventScopeInterface $events,
        private readonly RecordActivityScopeInterface $activity,
        private readonly TransactionRunner $transactions,
        private readonly PersistenceReset $persistence,
        private readonly LockTimeout $locks,
        private readonly OperationMonitor $monitor,
    ) {
    }

    /**
     * What a removal would do. Changes nothing.
     *
     * @throws SamplesRefused it is not installed, or has no samples loaded
     */
    public function preview(string $name, bool $all = false): SamplesReport
    {
        $this->monitor->package($name);

        return $this->stable->duringOneState(fn (): SamplesReport => $this->plan($this->installations->findByName($name) ?? throw SamplesRefused::notInstalled($name), $all)->report);
    }

    /**
     * @param string|null $fingerprint of the preview the user confirmed (SamplesReport::$fingerprint);
     *                                 null to remove whatever there is
     *
     * @throws SamplesRefused  nothing was changed
     * @throws SamplesOutdated what would go is not what was confirmed; nothing was changed
     */
    public function remove(string $name, bool $all = false, ?string $fingerprint = null): SamplesReport
    {
        try {
            return $this->transactions->run(function () use ($name, $all, $fingerprint): SamplesReport {
                $this->locks->limit();
                $this->monitor->package($name);
                $installation = $this->installations->lockByName($name) ?? throw SamplesRefused::notInstalled($name);
                $source = new RecordActivitySource(RecordActivityPath::Package, $name, $name.' '.$installation->getVersion());

                return $this->stable->duringOneState(function () use ($installation, $all, $fingerprint, $source): SamplesReport {
                    $plan = $this->plan($installation, $all);
                    if (null !== $fingerprint && $fingerprint !== $plan->report->fingerprint) {
                        throw new SamplesOutdated($plan->report);
                    }
                    $this->activity->within($source, fn () => $this->events->withoutEvents(fn () => $this->delete($plan->deletes)));
                    foreach ($plan->samples as $sample) {
                        $this->deleted->releaseUniqueValues($sample->object, $sample->id);
                    }
                    $installation->setSamples($plan->left);
                    $this->installations->save($installation);

                    return $plan->report;
                });
            });
        } catch (\Throwable $e) {
            // Rolled back: the installation must be read again.
            $this->persistence->reset();

            throw $this->locks->isCauseOf($e) ? SamplesRefused::busy($e) : $e;
        }
    }

    /**
     * @param list<RecordKey> $records in the order to delete them
     */
    private function delete(array $records): void
    {
        $totals = array_count_values(array_map(static fn (RecordKey $record): string => $record->object, $records));
        foreach ($records as $record) {
            $this->monitor->record($record->object, $totals[$record->object]);
            // Gone already with one it points at, when two point at each other.
            if (null === $this->whole->find($record->object, $record->id)) {
                continue;
            }
            try {
                $this->records->delete($record->object, $record->id);
            } catch (RecordDeleteRestricted $e) {
                $reason = $e->text();
                throw new SamplesRefused([new Message('package.samples.not_deletable', 'A record of "%object%" cannot be deleted: %reason%', ['object' => $record->object, 'reason' => $reason])], $e);
            }
        }
    }

    private function plan(PackageInstallation $installation, bool $all): RemovalPlan
    {
        $loaded = $installation->getSamples() ?? throw SamplesRefused::notLoaded($installation->getName());
        $this->monitor->phase(OperationMonitor::COUNTING);
        $archivedObjects = $this->archivedObjects($installation->getName());
        $objects = [];
        foreach ($this->exporter->ownedState($installation->getName())->documentsOf(DocumentKind::Object) as $object) {
            $objects[$object->id] = $object;
        }

        // The samples still here, and those changed; what is left known of those of an archived object.
        $samples = $changed = $left = [];
        $archived = 0;
        foreach ($loaded as $objectId => $entries) {
            $object = $objects[$objectId] ?? null;
            if (null === $object) {
                if (isset($archivedObjects[$objectId])) {
                    $left[$objectId] = $entries;
                    $archived += \count($entries);
                }
                continue;
            }
            $name = \is_string($object->spec['name'] ?? null) ? $object->spec['name'] : throw new \LogicException('An object has a name.');
            $fields = SampleRecords::fields($object);
            $this->monitor->item(OperationMonitor::COUNTING, $name, \count($loaded));
            foreach ($entries as ['id' => $id, 'prints' => $prints]) {
                $record = $this->whole->find($name, $id);
                if (null === $record) {
                    continue;
                }
                $key = new RecordKey($name, $id);
                $samples[(string) $key] = $key;
                if (!SampleRecords::isUnchanged($record, $prints, $fields)) {
                    $changed[(string) $key] = true;
                }
            }
        }

        $references = new SampleReferences($this->registry, $this->whole);
        $going = $all ? $this->allThatCanGo($samples, $references) : $this->untouched($samples, $changed, $references);
        $deleted = $this->reach($going, $references);
        $names = array_map(static fn ($object): mixed => $object->spec['name'] ?? null, $objects);
        foreach ($loaded as $objectId => $entries) {
            foreach ($entries as $key => $entry) {
                $record = \is_string($names[$objectId] ?? null) ? $names[$objectId].':'.$entry['id'] : '';
                if (isset($samples[$record]) && !isset($deleted[$record])) {
                    $left[$objectId][$key] = $entry;
                }
            }
        }

        return new RemovalPlan(
            $this->report($installation, $all, $samples, $changed, $deleted, $archived, $references),
            $this->inOrder($deleted, $references),
            array_values(array_intersect_key($samples, $deleted)),
            $left,
        );
    }

    /**
     * The samples nobody changed, with no record that stays pointing at them.
     *
     * @param array<string, RecordKey> $samples
     * @param array<string, true>      $changed
     *
     * @return array<string, RecordKey>
     */
    private function untouched(array $samples, array $changed, SampleReferences $references): array
    {
        $going = array_diff_key($samples, $changed);
        do {
            $before = \count($going);
            foreach ($going as $key => $sample) {
                foreach ($references->to($sample) as $pointer) {
                    // Another sample that goes is no reason to stay; any other record is.
                    if (!isset($going[(string) $pointer->record])) {
                        unset($going[$key]);
                        break;
                    }
                }
            }
        } while (\count($going) < $before);

        return $going;
    }

    /**
     * The samples left once those are taken out whose delete a "restrict" relation refuses: theirs,
     * or that of a record deleted with them.
     *
     * @param array<string, RecordKey> $samples
     *
     * @return array<string, RecordKey>
     */
    private function allThatCanGo(array $samples, SampleReferences $references): array
    {
        $going = $samples;
        while (true) {
            $deleted = $this->reach($going, $references);
            // From a record to those it is deleted with.
            $with = [];
            $held = [];
            foreach ($deleted as $key => $record) {
                foreach ($references->to($record) as $pointer) {
                    if (Pointer::DELETED === $pointer->effect) {
                        $with[(string) $pointer->record][] = $key;
                    } elseif (Pointer::HOLDS === $pointer->effect && !isset($deleted[(string) $pointer->record])) {
                        $held[] = $key;
                    }
                }
            }
            if ([] === $held) {
                return $going;
            }
            $staying = [];
            while (null !== $key = array_pop($held)) {
                if (!isset($staying[$key])) {
                    $staying[$key] = true;
                    $held = [...$held, ...$with[$key] ?? []];
                }
            }
            $going = array_diff_key($going, $staying);
        }
    }

    /**
     * The records given, and those deleted with them.
     *
     * @param array<string, RecordKey> $records
     *
     * @return array<string, RecordKey>
     */
    private function reach(array $records, SampleReferences $references): array
    {
        $reached = [];
        $next = array_values($records);
        while (null !== $record = array_pop($next)) {
            if (isset($reached[(string) $record])) {
                continue;
            }
            $reached[(string) $record] = $record;
            foreach ($references->to($record) as $pointer) {
                if (Pointer::DELETED === $pointer->effect) {
                    $next[] = $pointer->record;
                }
            }
        }

        return $reached;
    }

    /**
     * Each after those pointing at it: nothing is then emptied only to be deleted next, and no
     * "restrict" relation refuses it.
     *
     * @param array<string, RecordKey> $deleted
     *
     * @return list<RecordKey>
     */
    private function inOrder(array $deleted, SampleReferences $references): array
    {
        $ordered = $seen = [];
        $visit = static function (RecordKey $record) use (&$visit, &$ordered, &$seen, $deleted, $references): void {
            if (isset($seen[(string) $record])) {
                return;
            }
            $seen[(string) $record] = true;
            foreach ($references->to($record) as $pointer) {
                if (isset($deleted[(string) $pointer->record])) {
                    $visit($pointer->record);
                }
            }
            $ordered[] = $record;
        };
        foreach ($deleted as $record) {
            $visit($record);
        }

        return $ordered;
    }

    /**
     * @param array<string, RecordKey> $samples
     * @param array<string, true>      $changed
     * @param array<string, RecordKey> $deleted
     */
    private function report(PackageInstallation $installation, bool $all, array $samples, array $changed, array $deleted, int $archived, SampleReferences $references): SamplesReport
    {
        $counts = [];
        $count = static function (string $object, string $what) use (&$counts): void {
            $counts[$object][$what] = ($counts[$object][$what] ?? 0) + 1;
        };
        foreach ($samples as $key => $sample) {
            // Changed or not, only a relation makes one stay when all go.
            $count($sample->object, isset($deleted[$key]) ? 'removed' : (isset($changed[$key]) && !$all ? 'changed' : 'held'));
        }
        $emptied = [];
        foreach ($deleted as $key => $record) {
            if (!isset($samples[$key])) {
                $count($record->object, 'deleted');
            }
            foreach ($references->to($record) as $pointer) {
                if (Pointer::EMPTIED === $pointer->effect && !isset($deleted[(string) $pointer->record])) {
                    $emptied[(string) $pointer->record] = $pointer->record;
                }
            }
        }
        foreach ($emptied as $record) {
            $count($record->object, 'emptied');
        }
        ksort($counts);
        ksort($deleted);
        ksort($emptied);
        ksort($samples);

        return new SamplesReport(
            $installation->getName(),
            $installation->getVersion(),
            $all,
            array_map(static fn (string $object, array $of): SampleObject => new SampleObject($object, $of['removed'] ?? 0, $of['changed'] ?? 0, $of['held'] ?? 0, $of['deleted'] ?? 0, $of['emptied'] ?? 0), array_keys($counts), $counts),
            $archived,
            hash('sha256', json_encode([$installation->getVersion(), $all, array_keys($samples), array_keys($deleted), array_keys($emptied)], \JSON_THROW_ON_ERROR)),
        );
    }

    /**
     * @return array<string, true> the package's objects archived here, by their id in it
     */
    private function archivedObjects(string $package): array
    {
        $archived = array_flip(array_values(array_map(static fn (ObjectDefinitionDto $object): string => $object->id, $this->registry->archivedObjects())));
        $ids = [];
        foreach ($this->items->itemsOf($package) as $item) {
            if (ItemKind::Object === $item->getKind() && isset($archived[$item->getLocalId()])) {
                $ids[$item->getItemId()] = true;
            }
        }

        return $ids;
    }
}
