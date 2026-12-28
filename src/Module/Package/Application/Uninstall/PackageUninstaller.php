<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Uninstall;

use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Block\Contract\Dto\BlockSource;
use App\Module\Block\Contract\PackagedBlocksInterface;
use App\Module\Dashboard\Contract\Dto\DashboardSource;
use App\Module\Dashboard\Contract\WorkspaceDashboardsInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\FormDefinitionDto;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationSectionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Metadata\Contract\MetadataTranslationsInterface;
use App\Module\Metadata\Contract\StableMetadataInterface;
use App\Module\Metadata\Contract\WorkspaceNavigationInterface;
use App\Module\Package\Application\OperationMonitor;
use App\Module\Package\Application\PackageBlocks;
use App\Module\Package\Application\PackageExporter;
use App\Module\Package\Application\PackageRoles;
use App\Module\Package\Application\RequiredPackages;
use App\Module\Package\Application\SampleRecords;
use App\Module\Package\Application\SeedNames;
use App\Module\Package\Application\Upgrade\SeedFingerprints;
use App\Module\Package\Application\Upgrade\Snapshot;
use App\Module\Package\Application\WorkflowReferences;
use App\Module\Package\Domain\Exception\UninstallRefused;
use App\Module\Package\Domain\Model\ItemKind;
use App\Module\Package\Domain\Model\PackageInstallation;
use App\Module\Package\Domain\Repository\PackageInstallationRepository;
use App\Module\Package\Domain\Repository\PackageItemRepository;
use App\Module\Package\Domain\Repository\PersistenceReset;
use App\Module\Record\Contract\RecordCounterInterface;
use App\Module\Record\Contract\WholeRecordsInterface;
use App\Module\Workflow\Contract\Dto\WorkflowSource;
use App\Module\Workflow\Contract\PackagedWorkflowsInterface;
use App\Shared\Message\Message;
use App\Shared\Message\MessageList;
use App\Shared\Transaction\TransactionRunner;
use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\Package;

/**
 * Removes an installed package from the workspace: what it created and every record of its
 * objects, the user's own included, in one transaction. Installed again, it is as the first time.
 *
 * What it created is what the installation recorded, in core.package_item and in its snapshot
 * alike: an export under the package's name records the user's own items too, and those stay.
 *
 * Refused while anything that stays needs what goes. Telling so takes deleting the rest first: a
 * form of the package on its own object is no use of it, and the metadata does not know whose a
 * form is. The preview therefore does it too, but for the tables, and is rolled back.
 */
final class PackageUninstaller
{
    public function __construct(
        private readonly PackageInstallationRepository $installations,
        private readonly PackageItemRepository $items,
        private readonly PackageExporter $exporter,
        private readonly RequiredPackages $required,
        private readonly PackageRoles $packageRoles,
        private readonly SeedFingerprints $fingerprints,
        private readonly WholeRecordsInterface $records,
        private readonly MetadataManagerInterface $metadata,
        private readonly MetadataRegistryInterface $registry,
        private readonly StableMetadataInterface $stable,
        private readonly MetadataTranslationsInterface $translations,
        private readonly WorkspaceNavigationInterface $navigation,
        private readonly WorkspaceDashboardsInterface $dashboards,
        private readonly PackagedBlocksInterface $blocks,
        private readonly PackageBlocks $packageBlocks,
        private readonly WorkspaceRolesInterface $roles,
        private readonly PackagedWorkflowsInterface $workflows,
        private readonly RecordCounterInterface $counter,
        private readonly TransactionRunner $transactions,
        private readonly PersistenceReset $persistence,
        private readonly LockTimeout $locks,
        private readonly OperationMonitor $monitor,
    ) {
    }

    /**
     * What uninstalling it would delete, and why it cannot be when it cannot. Changes nothing.
     *
     * @throws UninstallRefused it is not installed, or something else is using what it holds
     */
    public function preview(string $name): UninstallReport
    {
        try {
            $this->transaction($name, function (PackageInstallation $installation): never {
                throw new PreviewCompleted($this->clear($installation, $this->ownedBy($installation)));
            });
        } catch (PreviewCompleted $completed) {
            return $completed->report;
        }
    }

    /**
     * @param string|null $fingerprint of the preview the user confirmed (UninstallReport::fingerprint());
     *                                 null to delete whatever there is
     *
     * @throws UninstallRefused nothing was changed
     * @throws PreviewOutdated  what would go is not what was confirmed; nothing was changed
     */
    public function uninstall(string $name, ?string $fingerprint = null): UninstallReport
    {
        return $this->transaction($name, function (PackageInstallation $installation) use ($fingerprint): UninstallReport {
            $owned = $this->ownedBy($installation);
            $report = $this->clear($installation, $owned);
            if ([] !== $report->refusals) {
                throw new UninstallRefused($report->refusals);
            }
            if (null !== $fingerprint && $fingerprint !== $report->fingerprint()) {
                throw new PreviewOutdated($report);
            }
            $this->monitor->phase(OperationMonitor::DELETING);
            $this->metadata->purgeObjects(array_keys($owned->objects));
            $this->deleteTexts($installation);
            $this->items->removeAll($installation->getName());
            $this->installations->remove($installation);
            // The last chance to stop it: dropped tables come back too, until the commit.
            $this->monitor->phase(OperationMonitor::DELETING);

            return $report;
        });
    }

    /**
     * @template T
     *
     * @param callable(PackageInstallation): T $operation
     *
     * @return T
     */
    private function transaction(string $name, callable $operation): mixed
    {
        try {
            return $this->transactions->run(function () use ($name, $operation): mixed {
                $this->locks->limit();
                $this->monitor->package($name);
                $this->monitor->phase(OperationMonitor::COUNTING);

                return $operation($this->installations->findByName($name) ?? throw UninstallRefused::notInstalled($name));
            });
        } catch (\Throwable $e) {
            // Rolled back: the entities it deleted must be read again.
            $this->persistence->reset();

            throw $this->locks->isCauseOf($e) ? UninstallRefused::busy($e) : $e;
        }
    }

    /**
     * Deletes everything but the objects, having looked at it all first: what is left using the
     * objects then is what stays.
     */
    private function clear(PackageInstallation $installation, OwnedItems $owned): UninstallReport
    {
        $name = $installation->getName();
        $objects = $this->objects($installation, $owned);
        [$going, $kept] = $this->roles($installation, $owned);
        $refusals = [...$this->dependents($name), ...$this->workflowsNeeded($owned)];
        $objectNames = array_keys($owned->objects);
        $personal = $this->dashboards->countPersonalShowing($objectNames);

        $this->monitor->phase(OperationMonitor::DELETING);
        foreach (array_keys($owned->sections) as $id) {
            $this->navigation->deleteSection($id);
        }
        foreach (array_keys($owned->dashboards) as $id) {
            $this->dashboards->delete($id);
        }
        foreach (array_keys($owned->workflows) as $id) {
            $this->workflows->delete($id);
        }
        foreach ($owned->forms as $form) {
            $this->metadata->deleteForm($form);
        }
        // Its forms are gone, the views of its objects are going: who places one still stays.
        $refusals = [...$refusals, ...$this->blocks->delete(array_keys($owned->blocks), $objectNames)];
        foreach (array_keys($going) as $role) {
            $this->roles->deleteRole($role);
        }
        foreach ($this->metadata->usesOfObjects($objectNames) as $object => $uses) {
            $refusals[] = new Message('package.uninstall.object_used', 'Its object "%object%" is used by what would stay: %uses%.', ['object' => $object, 'uses' => new MessageList($uses, ', ')]);
        }

        return new UninstallReport(
            $name,
            $installation->getVersion(),
            $objects,
            $owned->forms,
            array_values($owned->workflows),
            array_values($owned->dashboards),
            array_values($owned->blocks),
            array_values($owned->sections),
            $going,
            $kept,
            $personal,
            $this->unneeded($name),
            $refusals,
        );
    }

    /**
     * What this instance has of what the package installed, under the names it has now.
     */
    private function ownedBy(PackageInstallation $installation): OwnedItems
    {
        $installed = self::installedIds(Snapshot::toPackage($installation->getSnapshot()));
        $local = [];
        foreach ($this->items->itemsOf($installation->getName()) as $item) {
            if (isset($installed[$item->getKind()->value][$item->getItemId()])) {
                $local[$item->getKind()->value][$item->getLocalId()] = $item->getItemId();
            }
        }
        $of = static fn (ItemKind $kind): array => $local[$kind->value] ?? [];

        return new OwnedItems(
            array_filter([...$this->registry->allObjects(), ...$this->registry->archivedObjects()], static fn (ObjectDefinitionDto $object): bool => isset($of(ItemKind::Object)[$object->id])),
            $of(ItemKind::Object),
            $of(ItemKind::Field),
            array_values(array_map(static fn (FormDefinitionDto $form): string => $form->name, array_filter($this->registry->allForms(), static fn (FormDefinitionDto $form): bool => isset($of(ItemKind::Form)[$form->id])))),
            array_map(static fn (WorkflowSource $workflow): string => $workflow->name, array_intersect_key($this->workflows->all(), $of(ItemKind::Workflow))),
            array_map(static fn (DashboardSource $dashboard): string => $dashboard->name, array_intersect_key($this->dashboards->all(), $of(ItemKind::Dashboard))),
            array_map(static fn (BlockSource $block): string => $block->name, $this->packageBlocks->owned($of(ItemKind::Block))),
            array_intersect_key(array_column(array_map(static fn (NavigationSectionDto $section): array => [$section->id, $section->name], $this->navigation->sections()), 1, 0), $of(ItemKind::Section)),
            array_intersect_key($of(ItemKind::Role), $this->roles->roles(null)),
        );
    }

    /**
     * The ids of the items the installed version has, by kind.
     *
     * @return array<string, array<string, true>>
     */
    private static function installedIds(Package $installed): array
    {
        $ids = [];
        foreach ($installed->documents as $document) {
            $kind = match ($document->kind) {
                DocumentKind::Object => ItemKind::Object,
                DocumentKind::View => ItemKind::View,
                DocumentKind::Form => ItemKind::Form,
                DocumentKind::Workflow => ItemKind::Workflow,
                DocumentKind::Role => ItemKind::Role,
                DocumentKind::Dashboard => ItemKind::Dashboard,
                DocumentKind::Block => ItemKind::Block,
                default => null,
            };
            if (null !== $kind) {
                $ids[$kind->value][$document->id] = true;
            }
            // A field and a section are written in the document of what holds them.
            $within = match ($document->kind) {
                DocumentKind::Object => [ItemKind::Field->value => $document->spec['fields'] ?? null],
                DocumentKind::Navigation => [ItemKind::Section->value => $document->spec['sections'] ?? null],
                default => [],
            };
            foreach ($within as $of => $items) {
                foreach (\is_array($items) ? $items : [] as $item) {
                    if (\is_array($item) && \is_string($item['id'] ?? null)) {
                        $ids[$of][$item['id']] = true;
                    }
                }
            }
        }

        return $ids;
    }

    /**
     * Its objects, with the records and the fields the user has in them.
     *
     * @return list<UninstalledObject>
     */
    private function objects(PackageInstallation $installation, OwnedItems $owned): array
    {
        // Reading changes no metadata: without this its state is asked for at each record.
        $unchanged = $this->stable->duringOneState(fn (): array => $this->unchangedRecords($installation, $owned));
        $objects = [];
        foreach ($owned->objects as $name => $object) {
            $fields = array_filter([...$object->ownFields(), ...$object->archivedFields], static fn (FieldDefinitionDto $field): bool => !isset($owned->fieldIds[$field->id]));
            $objects[] = new UninstalledObject($name, $object->isActive ? $this->counter->count($name) : null, $unchanged[$name] ?? 0, array_keys($fields));
        }

        return $objects;
    }

    /**
     * How many records of each object are as the package's seeds wrote them, the samples loaded
     * included.
     *
     * @return array<string, int> by object, those without a seed left out
     */
    private function unchangedRecords(PackageInstallation $installation, OwnedItems $owned): array
    {
        $installed = Snapshot::toPackage($installation->getSnapshot());
        $counts = [];
        $seeds = SampleRecords::neededSeeds($installed);
        foreach ($seeds as $seed) {
            $before = SeedNames::object($installed, $seed->spec['object'] ?? null);
            $now = null === $before ? null : array_find($owned->objects, static fn (ObjectDefinitionDto $object): bool => $owned->objectIds[$object->id] === $before->id);
            $key = $seed->spec['key'] ?? null;
            if (null === $before || null === $now || !$now->isActive || !\is_string($key)) {
                continue;
            }
            // Its fields by the names they have now, found by their ids: a rename changes no record.
            $current = [];
            foreach ($now->fields as $field) {
                if (isset($owned->fieldIds[$field->id])) {
                    $current[$owned->fieldIds[$field->id]] = $field->name;
                }
            }
            $names = array_map(static fn (string $id): ?string => $current[$id] ?? null, SeedNames::ids($before));
            $keyNow = $names[$key] ?? null;
            if (null === $keyNow) {
                continue;
            }
            $printed = Snapshot::fingerprints($installation->getSnapshot(), $seed->path);
            $counts[$now->name] = 0;
            $this->monitor->item(OperationMonitor::COUNTING, $now->name, \count($seeds));
            foreach ($this->fingerprints->current($now->name, $keyNow) as $value => $record) {
                if (($printed[$value] ?? null) === SeedFingerprints::fingerprint($record, $names)) {
                    ++$counts[$now->name];
                }
            }
        }
        foreach ($installation->getSamples() ?? [] as $objectId => $samples) {
            $now = array_find($owned->objects, static fn (ObjectDefinitionDto $object): bool => $owned->objectIds[$object->id] === $objectId);
            if (null === $now || !$now->isActive) {
                continue;
            }
            $fields = [];
            foreach ($now->fields as $field) {
                if (isset($owned->fieldIds[$field->id])) {
                    $fields[$owned->fieldIds[$field->id]] = $field->name;
                }
            }
            $counts[$now->name] ??= 0;
            foreach ($samples as ['id' => $id, 'prints' => $prints]) {
                $record = $this->records->find($now->name, $id);
                if (null !== $record && SampleRecords::isUnchanged($record, $prints, $fields)) {
                    ++$counts[$now->name];
                }
            }
        }

        return $counts;
    }

    /**
     * Its roles: those nobody changed, with whom they are assigned to, and those the user gave or
     * took something, which stay as those an upgrade drops do.
     *
     * @return array{array<string, list<string>>, list<string>}
     */
    private function roles(PackageInstallation $installation, OwnedItems $owned): array
    {
        if ([] === $owned->roles) {
            return [[], []];
        }
        $name = $installation->getName();
        $specs = static function (Package $package): array {
            $roles = $package->documentsOf(DocumentKind::Role);

            return array_combine(array_map(static fn (Document $role): string => $role->id, $roles), array_map(static fn (Document $role): array => $role->spec, $roles));
        };
        $installed = $specs(Snapshot::toPackage($installation->getSnapshot()));
        $here = $specs($this->exporter->ownedState($name));
        $named = $this->required->items([$name, ...$this->required->requiredBy($name)]);

        $going = [];
        $kept = [];
        foreach ($owned->roles as $role => $id) {
            // Not ===: the snapshot is read back from jsonb, which orders the keys its own way.
            if (($here[$id] ?? null) == ($installed[$id] ?? null)
                && [] === $this->packageRoles->unnamed($role, $named->objectIds(), $named->fieldIds(), $named->workflowIdsByUuid(), $named->roleIds())) {
                $going[$role] = $this->roles->assigneesOf($role);
            } else {
                $kept[] = $role;
            }
        }

        return [$going, $kept];
    }

    /**
     * @return list<Message>
     */
    private function dependents(string $name): array
    {
        return array_map(
            static fn (PackageInstallation $dependent): Message => new Message('package.uninstall.required_by', '%package% requires it: uninstall that one first.', ['package' => $dependent->getName()]),
            $this->required->dependents($name),
        );
    }

    /**
     * Its workflows that still have something to do: a run waiting to be resumed, an active
     * workflow of the workspace calling it.
     *
     * @return list<Message>
     */
    private function workflowsNeeded(OwnedItems $owned): array
    {
        $refusals = [];
        foreach ($owned->workflows as $id => $name) {
            $waiting = $this->workflows->waitingRuns($id);
            if ([] !== $waiting) {
                $refusals[] = new Message('package.uninstall.runs_waiting', 'Its workflow "%workflow%" has runs waiting to be resumed: %runs%. Wait for them, or delete the workflow with them first.', ['workflow' => $name, 'runs' => implode(', ', $waiting)]);
            }
        }
        foreach ([] === $owned->workflows ? [] : $this->workflows->all() as $id => $workflow) {
            if (!$workflow->active || isset($owned->workflows[$id])) {
                continue;
            }
            foreach (array_intersect(WorkflowReferences::of($workflow->definition)['workflows'], $owned->workflows) as $called) {
                $refusals[] = new Message('package.uninstall.workflow_called', 'Its workflow "%workflow%" is called by the active workflow "%caller%", which would stay.', ['workflow' => $called, 'caller' => $workflow->name]);
            }
        }

        return $refusals;
    }

    /**
     * The packages it requires and no other installed one does.
     *
     * @return list<string>
     */
    private function unneeded(string $name): array
    {
        return array_values(array_filter(
            $this->required->requiredBy($name),
            fn (string $requirement): bool => null !== $this->installations->findByName($requirement) && 1 === \count($this->required->dependents($requirement)),
        ));
    }

    /**
     * The {t:name} texts it brought that nothing places any more, now that its layouts are gone.
     */
    private function deleteTexts(PackageInstallation $installation): void
    {
        $brought = [];
        foreach (Snapshot::toPackage($installation->getSnapshot())->documentsOf(DocumentKind::Translations) as $document) {
            $brought += \is_array($document->spec['entries'] ?? null) ? $document->spec['entries'] : [];
        }
        foreach ($this->translations->texts() as $text) {
            if ([] === $text->usedBy && isset($brought[$text->key()])) {
                $this->metadata->translate($this->translations->defaultLocale(), $text->key(), null);
            }
        }
    }
}
