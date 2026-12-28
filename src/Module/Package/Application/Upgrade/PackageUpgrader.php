<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Upgrade;

use App\Module\Block\Contract\Exception\InvalidBlockSource;
use App\Module\Block\Contract\PackagedBlocksInterface;
use App\Module\Dashboard\Contract\Exception\InvalidDashboardSource;
use App\Module\Dashboard\Contract\WorkspaceDashboardsInterface;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\Dto\TranslationEntryDto;
use App\Module\Metadata\Contract\Dto\TranslationKey;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\Exception\MetadataException;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Metadata\Contract\MetadataTranslationsInterface;
use App\Module\Package\Application\BlockNames;
use App\Module\Package\Application\DashboardReferences;
use App\Module\Package\Application\OperationMonitor;
use App\Module\Package\Application\PackageBlocks;
use App\Module\Package\Application\PackageExporter;
use App\Module\Package\Application\PackageInstaller;
use App\Module\Package\Application\PackageNames;
use App\Module\Package\Application\PackageNavigation;
use App\Module\Package\Application\PackageRoles;
use App\Module\Package\Application\RequiredItems;
use App\Module\Package\Application\RequiredPackages;
use App\Module\Package\Application\RoleTargets;
use App\Module\Package\Application\SampleRecords;
use App\Module\Package\Application\SeedWriter;
use App\Module\Package\Application\WorkflowReferences;
use App\Module\Package\Domain\Exception\InstallRefused;
use App\Module\Package\Domain\Exception\UpgradeRefused;
use App\Module\Package\Domain\Model\ItemKind;
use App\Module\Package\Domain\Model\PackageInstallation;
use App\Module\Package\Domain\Model\PackageItem;
use App\Module\Package\Domain\Repository\PackageInstallationRepository;
use App\Module\Package\Domain\Repository\PackageItemRepository;
use App\Module\Package\Domain\Repository\PersistenceReset;
use App\Module\Record\Contract\Dto\RecordActivityPath;
use App\Module\Record\Contract\Dto\RecordActivitySource;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Exception\RecordDeleteRestricted;
use App\Module\Record\Contract\Exception\RecordValidationFailed;
use App\Module\Record\Contract\RecordActivityScopeInterface;
use App\Module\Record\Contract\RecordEventScopeInterface;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Workflow\Contract\Exception\InvalidWorkflowSource;
use App\Module\Workflow\Contract\PackagedWorkflowsInterface;
use App\Shared\Message\Message;
use App\Shared\Message\MessageList;
use App\Shared\Transaction\TransactionRunner;
use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\FieldTypes\FieldTypeCatalog;
use Fedale\PackageFormat\FieldTypes\ReferenceKind;
use Fedale\PackageFormat\Format;
use Fedale\PackageFormat\Package;
use Fedale\PackageFormat\PackageChecker;
use Fedale\PackageFormat\SeedRecords;
use Fedale\PackageFormat\Versions\ItemState;
use Fedale\PackageFormat\Versions\ItemStates;
use Fedale\PackageFormat\Versions\VersionCheck;
use Fedale\PackageFormat\WorkflowLinks;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Yaml\Yaml;

/**
 * Upgrades an installed package to a new version: only what the new version changed is
 * applied, what the instance changed is kept, and an item both changed is a conflict, stopped
 * unless a strategy says who wins (see UpgradePlan). All in one transaction, through the same
 * metadata API as the admin; a dry run goes all the way, then rolls back.
 *
 * The order: renames (an object or a field keeps its table, column and every reference); new
 * objects and fields; changed fields and objects; texts; views and forms; workflows, each new or
 * changed one a draft (the active version keeps running until an admin activates it); roles (what
 * an admin gave one of them that the package can't say is kept, see PackageRoles); dashboards; blocks,
 * the new ones there, empty, before the views and forms placing them; the
 * navigation; translations; last, what the new version removed: views, forms, dashboards and
 * blocks deleted, fields and objects
 * archived (their data kept), workflows deactivated and roles detached, both left to the instance
 * (a role keeps its permissions and its members: taking them away would lock people out).
 *
 * A field no longer required or unique is so before anything is written; one made required or
 * unique is so at the end, once the migration steps and the seeds have filled it and the forms
 * ask for it. Its records not following the rule even then refuse the upgrade.
 *
 * Changes the app cannot make to an existing item (a field's type, an object's icon, a field
 * moved to another object) refuse the upgrade.
 *
 * Packages requiring packages: the new version is checked against its requirements as
 * installed (one missing or outside its constraint refuses it: upgrade the requirement first),
 * and the new version of a required package against the packages requiring it (one it would
 * break, an item they reference removed or a version past their constraint, refuses it).
 */
final class PackageUpgrader
{
    public function __construct(
        private readonly PackageChecker $checker,
        private readonly ItemStates $states,
        private readonly PackageExporter $exporter,
        private readonly FieldTypeCatalog $fieldTypes,
        private readonly MetadataManagerInterface $metadata,
        private readonly MetadataRegistryInterface $registry,
        private readonly MetadataTranslationsInterface $translations,
        private readonly PackageInstallationRepository $installations,
        private readonly PackageItemRepository $items,
        private readonly TransactionRunner $transactions,
        private readonly SeedRecords $seedRecords,
        private readonly PersistenceReset $persistence,
        private readonly RecordManagerInterface $records,
        private readonly RecordEventScopeInterface $recordEvents,
        private readonly RecordFinderInterface $finder,
        private readonly SeedPlanner $seedPlanner,
        private readonly SeedWriter $seedWriter,
        private readonly RecordActivityScopeInterface $recordActivity,
        private readonly SeedFingerprints $fingerprints,
        private readonly NextBase $nextBase,
        private readonly TrialReads $trialReads,
        private readonly RequiredPackages $required,
        private readonly PackagedWorkflowsInterface $workflows,
        private readonly PackageRoles $roles,
        private readonly PackageNavigation $navigation,
        private readonly WorkspaceDashboardsInterface $dashboards,
        private readonly PackagedBlocksInterface $blocks,
        private readonly PackageBlocks $blockNames,
        private readonly OperationMonitor $monitor,
        private readonly SampleRecords $samples,
    ) {
    }

    /**
     * @param Strategy|Resolution|null $resolution who wins the conflicts: one strategy for all, or
     *                                             item by item; null when there must be none
     *
     * @throws UpgradeRefused nothing was changed
     */
    public function upgrade(Package $theirs, string $source, Strategy|Resolution|null $resolution = null, bool $dryRun = false): UpgradeReport
    {
        $resolution = $resolution instanceof Resolution ? $resolution : new Resolution($resolution);
        $prepared = $this->prepare($theirs, $resolution);
        [$installation, $base, $mine, $plan, $seeds, $steps, $required, $theirs] = $prepared;

        $unresolved = [
            ...array_map(static fn (Change $change): Message => new Message('package.upgrade.changed_here_too', '%change%, changed here too', ['change' => $change->describe()]), array_values(array_filter($plan->conflicts(), static fn (Change $change): bool => null === $resolution->for($change->key())))),
            ...array_map(static fn (array $conflict): Message => $conflict['description'], array_values(array_filter($seeds->conflicts, static fn (array $conflict): bool => null === $resolution->for($conflict['key'])))),
        ];
        if ([] !== $unresolved) {
            throw UpgradeRefused::conflicts($unresolved);
        }
        $changes = $plan->toApply($resolution);
        $refusals = [...$this->unsupported($changes, $mine), ...$this->collisions($changes, $mine)];
        if ([] !== $refusals) {
            throw new UpgradeRefused($refusals);
        }

        $report = new UpgradeReport(
            $theirs->name(),
            $installation->getVersion(),
            $theirs->version(),
            $dryRun,
            [
                ...array_map(static fn (Change $change): Message => $change->describe(), $changes),
                ...self::stepDescriptions($steps),
                ...$seeds->applied,
            ],
            [
                ...array_map(static fn (Change $change): Message => $change->describe(), array_values(array_filter($plan->conflicts(), static fn (Change $change): bool => Strategy::Keep === $resolution->for($change->key())))),
                ...array_map(static fn (array $conflict): Message => $conflict['description'], array_values(array_filter($seeds->conflicts, static fn (array $conflict): bool => Strategy::Keep === $resolution->for($conflict['key'])))),
            ],
            $this->newSamples($theirs, $installation),
        );
        try {
            return $this->transactions->run(function () use ($theirs, $base, $mine, $changes, $steps, $seeds, $required, $installation, $source, $report, $dryRun): UpgradeReport {
                $this->recordActivity->within(new RecordActivitySource(RecordActivityPath::Package, $theirs->name(), $theirs->name().' '.$theirs->version()), fn () => $this->apply($theirs, $mine, $changes, $steps, $seeds, $required));
                $this->monitor->phase(OperationMonitor::FINISHING);
                // The references to the required packages as the new version names them: ids.
                $owned = $this->exporter->ownedState($theirs->name(), $required['names']);
                // What the user changed stays the user's: neither an item nor a record of theirs
                // is taken for the package's.
                $next = $this->nextBase->of($base, $theirs, $mine, $changes, $owned);
                $snapshot = Snapshot::of($next, $theirs, $this->seedRecords, $seeds->fingerprints($this->fingerprints->of($next, $theirs, $owned)));
                // A dry run leaves the installation alone: the entity would keep the new version
                // in memory after the rollback.
                if ($dryRun) {
                    throw new UpgradeRolledBack($report);
                }
                $installation->upgradeTo($theirs->version(), $source, $snapshot);
                $this->installations->save($installation);

                return $report;
            });
        } catch (UpgradeRolledBack $rolledBack) {
            $this->persistence->reset();

            return $rolledBack->report;
        } catch (\Throwable $e) {
            // Rolled back too: the entities it changed must not outlive it.
            $this->persistence->reset();

            throw $e;
        }
    }

    /**
     * What an upgrade would do, without doing any of it: the changes no one disputes, the
     * conflicts with both versions of each, and the refusals. For the admin, before it asks the
     * user to choose.
     *
     * @param Resolution $resolution what is already chosen: the changes are then those the
     *                               upgrade makes with it, the conflicts still all of them
     */
    public function preview(Package $theirs, Resolution $resolution = new Resolution()): UpgradePreview
    {
        try {
            [$installation, , $mine, $plan, $seeds, $steps, $required, $theirs] = $this->prepare($theirs, $resolution);
        } catch (UpgradeRefused $e) {
            $installed = $this->installations->findByName($theirs->name());

            return new UpgradePreview($theirs->name(), $installed?->getVersion() ?? '', $theirs->version(), [], [], $e->reasons);
        }
        $undisputed = $plan->toApply($resolution);

        return new UpgradePreview(
            $theirs->name(),
            $installation->getVersion(),
            $theirs->version(),
            [...array_map(static fn (Change $change): Message => $change->describe(), $undisputed), ...self::stepDescriptions($steps), ...$seeds->applied],
            [
                ...array_map(static fn (Change $change): ConflictView => new ConflictView(
                    $change->key(),
                    $change->describe(),
                    null === $change->mine ? null : Yaml::dump($change->mine->value, 6, 2),
                    null === $change->theirs ? null : Yaml::dump($change->theirs->value, 6, 2),
                ), $plan->conflicts()),
                ...array_map(static fn (array $conflict): ConflictView => new ConflictView($conflict['key'], $conflict['description']), $seeds->conflicts),
            ],
            [...$this->unsupported($undisputed, $mine), ...$this->collisions($undisputed, $mine)],
            $this->trialReads->ofUpgrade($undisputed, $seeds, $steps, $theirs, $mine, $required['packages'], $required['items']),
            $this->trialReads->writes($undisputed, $seeds, $steps, $theirs, $mine, $required['items']),
            $undisputed,
            $this->newSamples($theirs, $installation),
        );
    }

    /**
     * The sample records the new version has and this instance does not: none is loaded by an
     * upgrade, which says so. None when some are loaded already.
     */
    private function newSamples(Package $theirs, PackageInstallation $installation): int
    {
        return null === $installation->getSamples() ? $this->samples->count($theirs) : 0;
    }

    /**
     * Everything an upgrade decides before it changes anything.
     *
     * @return array{PackageInstallation, Package, Package, UpgradePlan, SeedChanges, list<array{version: string, from: string, to: string}>, array{packages: list<Package>, names: list<string>, items: RequiredItems}, Package} the installation, the version installed, what the instance holds, the plan, the records, the migration steps, the required packages, the new version (its workflows as the app writes them)
     *
     * @throws UpgradeRefused
     */
    private function prepare(Package $theirs, Resolution $resolution): array
    {
        $this->monitor->package($theirs->name());
        $this->monitor->phase(OperationMonitor::COMPARING);
        // Its requirements as installed: never upgraded along the way, as at an install.
        $required = $this->required->installed($theirs);
        $problems = $this->checker->check($theirs, $required);
        if ([] !== $problems) {
            throw new UpgradeRefused(array_map(strval(...), $problems));
        }
        $installation = $this->installations->findByName($theirs->name()) ?? throw UpgradeRefused::notInstalled($theirs->name());
        if (!version_compare($theirs->version(), $installation->getVersion(), '>')) {
            throw UpgradeRefused::notNewer($theirs->name(), $installation->getVersion(), $theirs->version());
        }
        // The new version's requirements and the installed one's: a field this instance holds
        // may still point at a package the new version no longer requires.
        $names = array_values(array_unique([...array_map(static fn (Package $requirement): string => $requirement->name(), $required), ...$this->required->requiredBy($theirs->name())]));
        $requirements = ['packages' => $required, 'names' => $names, 'items' => $this->required->items($names)];

        // Links by id, as the instance's state has them: a version written, or installed, when a
        // package could only name their object must not look changed.
        $objectIds = $requirements['items']->objectIds();
        $theirs = $this->withCanonicalWorkflows(WorkflowLinks::toIds($theirs, $objectIds));
        $mine = $this->exporter->ownedState($theirs->name());
        $base = WorkflowLinks::toIds(Snapshot::toPackage($installation->getSnapshot()), $objectIds);
        $baseStates = $this->states->of($base);
        $theirStates = $this->states->of($theirs);
        $steps = self::migrations($theirs, $installation->getVersion());
        $refusals = [
            ...VersionCheck::problems($baseStates, $theirStates, $installation->getVersion(), $theirs->version(), [] !== $steps),
            ...$this->stepProblems($steps, $baseStates, $theirStates),
            ...$this->dependentProblems($theirs),
        ];
        if ([] !== $refusals) {
            throw new UpgradeRefused($refusals);
        }

        return [
            $installation,
            $base,
            $mine,
            UpgradePlan::compute($baseStates, $theirStates, $this->states->of($mine)),
            $this->seedPlanner->plan($base, $installation->getSnapshot(), $theirs, $mine, $resolution),
            $steps,
            $requirements,
            $theirs,
        ];
    }

    /**
     * The new version, its workflows' definitions as the app writes them: the instance's state
     * holds them so (a default filled in, an order of keys), and a definition written otherwise
     * must not look changed.
     *
     * @throws UpgradeRefused a definition whose structure the app refuses
     */
    private function withCanonicalWorkflows(Package $package): Package
    {
        if ([] === $package->documentsOf(DocumentKind::Workflow)) {
            return $package;
        }
        $documents = [];
        foreach ($package->documents as $document) {
            if (DocumentKind::Workflow === $document->kind) {
                [$named, $back] = WorkflowReferences::standIns(self::map($document->spec['definition'] ?? null));
                try {
                    $definition = $back($this->workflows->canonical($named));
                } catch (InvalidWorkflowSource $e) {
                    throw UpgradeRefused::at($document->path, 'spec.definition', new MessageList($e->located(), ' '));
                }
                $document = new Document($document->kind, $document->id, ['definition' => $definition] + $document->spec, $document->path);
            }
            $documents[] = $document;
        }

        return new Package($package->manifest, $documents, $package->directory, $package->files);
    }

    /**
     * What the new version would break in the installed packages requiring it: each checked,
     * as this instance holds it now (the user may have added or dropped a reference since), the
     * new version in place of the installed one. Only what the new version breaks is reported:
     * a problem the check finds with the installed version too is not this upgrade's.
     *
     * @return list<Message>
     */
    private function dependentProblems(Package $theirs): array
    {
        $problems = [];
        foreach ($this->required->dependents($theirs->name()) as $installation) {
            $installed = Snapshot::toPackage($installation->getSnapshot());
            // Its items now, its manifest (what it requires) and seeds as installed.
            $current = new Package($installed->manifest, [...$this->exporter->ownedState($installation->getName())->documents, ...$installed->documentsOf(DocumentKind::Seed)]);
            $now = $this->required->installed($current);
            $then = array_map(static fn (Package $requirement): Package => $requirement->name() === $theirs->name() ? $theirs : $requirement, $now);
            $before = array_map(strval(...), $this->checker->check($current, $now));
            foreach (array_diff(array_map(strval(...), $this->checker->check($current, $then)), $before) as $problem) {
                // The checker's problem is English only.
                $problems[] = new Message('package.upgrade.breaks_dependent', '%package% %version%, which requires %required%: %problem%', ['package' => $installation->getName(), 'version' => $installation->getVersion(), 'required' => $theirs->name(), 'problem' => $problem]);
            }
        }

        return $problems;
    }

    /**
     * @param list<array{version: string, from: string, to: string}> $steps
     *
     * @return list<Message>
     */
    private static function stepDescriptions(array $steps): array
    {
        return array_map(static fn (array $step): Message => new Message('package.upgrade.migration_step', '%manifest%: migration %version%: copy_values %from% to %to%', ['manifest' => Format::MANIFEST, 'version' => $step['version'], 'from' => $step['from'], 'to' => $step['to']]), $steps);
    }

    /**
     * @param list<Change>                                                              $changes
     * @param list<array{version: string, from: string, to: string}>                    $steps
     * @param array{packages: list<Package>, names: list<string>, items: RequiredItems} $required
     */
    private function apply(Package $theirs, Package $mine, array $changes, array $steps, SeedChanges $seeds, array $required): void
    {
        $names = new CurrentNames($this->fieldTypes);
        $names->learn($mine);
        $names->learnRequired($required['items']);
        $byKind = [];
        foreach ($changes as $change) {
            $byKind[$change->state()->kind][$change->action->value][] = $change;
        }
        $items = [];

        // Renames first: everything after names items as the new version does.
        foreach ($byKind['object']['change'] ?? [] as $change) {
            $new = self::value($change->theirs);
            if (null !== $change->mine && $new['name'] !== self::value($change->mine)['name']) {
                $this->step($change, fn () => $this->metadata->renameObject($names->object($change->state()->id), self::string($new['name'])));
                $names->renameObject($change->state()->id, self::string($new['name']));
            }
        }
        foreach ($byKind['field']['change'] ?? [] as $change) {
            $new = self::value($change->theirs);
            if (null !== $change->mine && $new['name'] !== self::value($change->mine)['name']) {
                $id = $change->state()->id;
                $this->step($change, fn () => $this->metadata->renameField($names->objectOfField($id), $names->field($id), self::string($new['name'])));
                $names->renameField($id, self::string($new['object']), self::string($new['name']));
            }
        }

        // Stopped, and left to the instance: its runs, its versions stay. Before the rules, since
        // a workflow running may need a field unique.
        $gone = [];
        foreach ($byKind['workflow']['remove'] ?? [] as $change) {
            $localId = $this->localId(ItemKind::Workflow, $change->state()->id, $theirs->name());
            if (null !== $localId) {
                $this->workflows->deactivate($localId);
                $gone[] = $localId;
            }
        }
        foreach ($byKind['field']['change'] ?? [] as $change) {
            $this->changeRules($change, $names, adding: false);
        }

        foreach ($byKind['object']['add'] ?? [] as $change) {
            $new = self::value($change->theirs);
            $localId = $this->step($change, fn (): string => $this->metadata->createObject(self::string($new['name']), self::string($new['label']), self::string($new['plural']), \is_string($new['icon']) ? $new['icon'] : null, PackageInstaller::keyType($new['key'] ?? null)));
            $names->renameObject($change->state()->id, self::string($new['name']));
            $items[] = $this->item($theirs, ItemKind::Object, $change->state()->id, $localId);
        }
        // New fields: their names are known first, for the settings naming one another.
        foreach ($byKind['field']['add'] ?? [] as $change) {
            $new = self::value($change->theirs);
            $names->renameField($change->state()->id, self::string($new['object']), self::string($new['name']));
        }
        foreach ($this->inOrder($byKind['field']['add'] ?? []) as $change) {
            $new = self::value($change->theirs);
            $localId = $this->step($change, fn (): string => $this->metadata->createField(
                $names->object(self::string($new['object'])),
                self::string($new['name']),
                self::string($new['type']),
                self::string($new['label']),
                true === $new['required'],
                true === $new['unique'],
                $names->settings(self::string($new['type']), self::keyed($new['settings'])),
            ));
            $items[] = $this->item($theirs, ItemKind::Field, $change->state()->id, $localId);
        }

        foreach ([...$byKind['field']['change'] ?? [], ...$byKind['field']['add'] ?? []] as $change) {
            $this->changeField($change, $names);
        }
        // A restriction lifted or loosened before the label fields change (a field may become
        // one), one added or tightened after (the field may have stopped being one).
        $restrictions = [...$byKind['field']['change'] ?? [], ...$byKind['field']['add'] ?? []];
        foreach ($restrictions as $change) {
            $this->restrict($change, $names, loosening: true);
        }
        foreach ([...$byKind['object']['change'] ?? [], ...$byKind['object']['add'] ?? []] as $change) {
            $this->changeObject($change, $names);
        }
        foreach ($restrictions as $change) {
            $this->restrict($change, $names, loosening: false);
        }
        // The migration steps: every field they read from or write to exists now, none is
        // archived yet.
        foreach ($steps as $step) {
            $this->copyValues($step, $names);
        }
        $this->applySeeds($theirs, $seeds, $names, $required);

        // The texts before the layouts placing them; in the default language first.
        $translations = [...$byKind['translation']['add'] ?? [], ...$byKind['translation']['change'] ?? []];
        $default = $this->translations->defaultLocale();
        usort($translations, static fn (Change $a, Change $b): int => ($b->state()->extra['locale'] === $default) <=> ($a->state()->extra['locale'] === $default));
        $enabled = $this->translations->locales();
        $this->translate(array_filter($translations, static fn (Change $change): bool => TranslationKey::isText(self::string($change->state()->extra['key']))), $names, $enabled);

        // New, or back after the instance deleted them: there for the layouts that place them.
        $blocks = [...$byKind['block']['change'] ?? [], ...$byKind['block']['add'] ?? []];
        foreach ($blocks as $change) {
            if (null === $change->mine) {
                $name = self::string(self::value($change->theirs)['name']);
                $this->forget($theirs->name(), $this->localId(ItemKind::Block, $change->state()->id, $theirs->name()));
                $items[] = $this->item($theirs, ItemKind::Block, $change->state()->id, $this->blockStep($change, fn (): string => $this->blocks->reserve($name)));
                $names->nameBlock($change->state()->id, $name);
            }
        }

        foreach ([...$byKind['view']['change'] ?? [], ...$byKind['view']['add'] ?? []] as $change) {
            $items = [...$items, ...$this->saveView($change, $theirs, $names)];
        }
        foreach ([...$byKind['form']['change'] ?? [], ...$byKind['form']['add'] ?? []] as $change) {
            $items = [...$items, ...$this->saveForm($change, $theirs, $names)];
        }
        // The workflows, every object they name there by now; a run_workflow names the new
        // version's names.
        foreach ($theirs->documentsOf(DocumentKind::Workflow) as $workflow) {
            $names->renameWorkflow($workflow->id, self::string($workflow->spec['name'] ?? null));
        }
        foreach ([...$byKind['workflow']['change'] ?? [], ...$byKind['workflow']['add'] ?? []] as $change) {
            $items = [...$items, ...$this->saveWorkflow($change, $theirs, $names)];
        }
        [$roles, $formerRoles] = $this->saveRoles([...$byKind['role']['change'] ?? [], ...$byKind['role']['add'] ?? []], $theirs, $mine, $names, $required['items'], $items);
        $items = [...$items, ...$roles];

        // The dashboards, once the roles that see them exist, then the navigation, which lists
        // them; the translations of their labels, which follow a rename.
        foreach ([...$byKind['dashboard']['change'] ?? [], ...$byKind['dashboard']['add'] ?? []] as $change) {
            $items = [...$items, ...$this->saveDashboard($change, $theirs, $names, $required['items'])];
        }
        // As the new version names them: its items recorded so far, and those just created or renamed.
        $blockNames = $this->blockNames->names([...$required['names'], $theirs->name()], $items);
        foreach ($blocks as $change) {
            $id = $change->state()->id;
            $created = array_find($items, static fn (PackageItem $item): bool => ItemKind::Block === $item->getKind() && $id === $item->getItemId());
            $localId = $created?->getLocalId() ?? $this->localId(ItemKind::Block, $id, $theirs->name()) ?? throw new \LogicException(\sprintf('No block has the id "%s".', $id));
            $this->blockStep($change, fn () => $this->blocks->save($localId, $blockNames->toNames(self::map(self::value($change->theirs)['definition']))));
        }
        [$sections, $forgotten] = $this->saveNavigation($byKind['section'] ?? [], $byKind['hidden'] ?? [], $theirs, $names, $required['names'], $items);
        $items = [...$items, ...$sections];
        $this->translate(array_filter($translations, static fn (Change $change): bool => !TranslationKey::isText(self::string($change->state()->extra['key']))), $names, $enabled, $blockNames);

        // What the new version removed, last: nothing of it may still be in use.
        foreach ($byKind['translation']['remove'] ?? [] as $change) {
            $locale = self::string($change->state()->extra['locale']);
            if (\in_array($locale, $enabled, true)) {
                $id = $names->translationKey(substr($change->state()->id, \strlen($locale) + 1));
                // What a block's item opened may have gone from its names with it.
                $key = $blockNames->knowsKey($id) ? $blockNames->keyToName($id) : null;
                // A text of a dashboard or a block no longer there took its translations with it.
                if (null !== $key && ((!str_starts_with($key, TranslationKey::dashboard('')) && !str_starts_with($key, TranslationKey::block(''))) || $this->hasText($locale, $key))) {
                    $this->step($change, fn () => $this->metadata->translate($locale, $key, null));
                }
            }
        }
        $gone = [...$gone, ...$formerRoles, ...$forgotten];
        foreach ($byKind['role']['remove'] ?? [] as $change) {
            // Left to the instance, as it is: only no longer the package's.
            $gone[] = $this->localId(ItemKind::Role, $change->state()->id, $theirs->name());
        }
        foreach ($byKind['dashboard']['remove'] ?? [] as $change) {
            $localId = $this->localId(ItemKind::Dashboard, $change->state()->id, $theirs->name());
            if (null !== $localId) {
                $this->dashboards->delete($localId);
                $gone[] = $localId;
            }
        }
        foreach ($byKind['view']['remove'] ?? [] as $change) {
            $old = self::value($change->mine);
            $this->step($change, fn () => $this->metadata->deleteView($names->object(self::string($old['object'])), ViewKind::from(self::string($old['kind'])), self::string($old['name'])));
            $gone[] = $this->localId(ItemKind::View, $change->state()->id, $theirs->name());
        }
        foreach ($byKind['form']['remove'] ?? [] as $change) {
            $this->step($change, fn () => $this->metadata->deleteForm(self::string(self::value($change->mine)['name'])));
            $gone[] = $this->localId(ItemKind::Form, $change->state()->id, $theirs->name());
        }
        // The layouts that placed them are those of the new version by now.
        $removed = [];
        foreach ($byKind['block']['remove'] ?? [] as $change) {
            $removed[] = $this->localId(ItemKind::Block, $change->state()->id, $theirs->name());
        }
        $removed = array_values(array_filter($removed, is_string(...)));
        if ([] !== $problems = $this->blocks->delete($removed)) {
            throw new UpgradeRefused($problems);
        }
        $gone = [...$gone, ...$removed];
        // The records are written and the forms are those of the new version.
        foreach ($byKind['field']['change'] ?? [] as $change) {
            $this->changeRules($change, $names, adding: true);
        }
        foreach ($byKind['field']['remove'] ?? [] as $change) {
            $id = $change->state()->id;
            $this->step($change, fn () => $this->metadata->archiveField($names->objectOfField($id), $names->field($id)));
        }
        foreach ($byKind['object']['remove'] ?? [] as $change) {
            $this->step($change, fn () => $this->metadata->archiveObject($names->object($change->state()->id)));
        }

        $this->items->remove($theirs->name(), array_values(array_filter($gone, is_string(...))));
        $this->items->add($items);
    }

    /**
     * The records of the seeds: every record a reference may name is looked up by its key first,
     * those of the required packages' seeds too, the records of this version written, those it
     * removed deleted.
     *
     * @param array{packages: list<Package>, names: list<string>, items: RequiredItems} $required
     */
    private function applySeeds(Package $theirs, SeedChanges $seeds, CurrentNames $names, array $required): void
    {
        if ([] === $seeds->writes && [] === $seeds->deletes) {
            return;
        }
        $keys = $this->fingerprints->keys($theirs, $names) + $this->required->records($theirs, $required['packages'], $required['items']);
        try {
            $this->seedWriter->write($theirs, new PackageNames($theirs, $required['items']), $seeds->writes, $keys, $names);
        } catch (InstallRefused $e) {
            throw new UpgradeRefused($e->reasons);
        }
        foreach ($seeds->deletes as [$object, $id]) {
            $this->monitor->record($names->object($object), \count($seeds->deletes));
            try {
                // A package's records are installed, not written by anyone: no workflow runs on them.
                $this->recordEvents->withoutEvents(fn () => $this->records->delete($names->object($object), $id));
            } catch (RecordDeleteRestricted $e) {
                throw UpgradeRefused::at('seeds', self::record($id, $names->object($object)), $e->text());
            }
        }
    }

    /**
     * The migration steps of every version after the one installed, in version order.
     *
     * @return list<array{version: string, from: string, to: string}>
     */
    private static function migrations(Package $theirs, string $installed): array
    {
        $migrations = \is_array($theirs->manifest->spec['migrations'] ?? null) ? $theirs->manifest->spec['migrations'] : [];
        $versions = array_values(array_filter(array_map(strval(...), array_keys($migrations)), static fn (string $version): bool => version_compare($version, $installed, '>') && version_compare($version, $theirs->version(), '<=')));
        usort($versions, static fn (string $a, string $b): int => version_compare($a, $b));
        $steps = [];
        foreach ($versions as $version) {
            foreach (self::map($migrations[$version]) as $step) {
                $step = self::map($step);
                $steps[] = ['version' => $version, 'from' => self::string($step['from'] ?? null), 'to' => self::string($step['to'] ?? null)];
            }
        }

        return $steps;
    }

    /**
     * A step copies between two fields of one object, the first of the version installed or the
     * new one, the second of the new one; files are not copied.
     *
     * @param list<array{version: string, from: string, to: string}> $steps
     * @param array<string, ItemState>                               $base
     * @param array<string, ItemState>                               $theirs
     *
     * @return list<Message>
     */
    private function stepProblems(array $steps, array $base, array $theirs): array
    {
        $problems = [];
        foreach ($steps as $step) {
            $from = $theirs['field:'.$step['from']] ?? $base['field:'.$step['from']] ?? null;
            $to = $theirs['field:'.$step['to']] ?? null;
            $problem = match (true) {
                null === $from || null === $to => new Message('package.upgrade.copy_values.not_in_package', 'both fields must be fields of the package.'),
                self::value($from)['object'] !== self::value($to)['object'] => new Message('package.upgrade.copy_values.other_objects', 'both fields must be of one object.'),
                'file' === self::value($from)['type'] || 'file' === self::value($to)['type'] => new Message('package.upgrade.copy_values.files', 'files cannot be copied.'),
                default => null,
            };
            if (null !== $problem) {
                $problems[] = new Message('package.upgrade.copy_values.refused', '%manifest%: spec.migrations.%version%: copy_values %from% to %to%: %problem%', ['manifest' => Format::MANIFEST, 'version' => $step['version'], 'from' => $step['from'], 'to' => $step['to'], 'problem' => $problem]);
            }
        }

        return $problems;
    }

    /**
     * @param array{version: string, from: string, to: string} $step
     */
    private function copyValues(array $step, CurrentNames $names): void
    {
        $object = $names->objectOfField($step['to']);
        $from = $names->field($step['from']);
        $to = $names->field($step['to']);
        foreach ($this->finder->each($object) as $record) {
            try {
                $this->recordEvents->withoutEvents(fn () => $this->records->update($record->id, new RecordInput($object, [$to => $record->values[$from] ?? null])));
            } catch (RecordValidationFailed $e) {
                // The record module's message is English only.
                throw UpgradeRefused::at(Format::MANIFEST, new Message('package.upgrade.migration', 'migration %version%', ['version' => $step['version']]), new Message('package.upgrade.record_refused', '%record%: %message%', ['record' => self::record($record->id, $object), 'message' => $e->getMessage()]));
            }
        }
    }

    private function changeField(Change $change, CurrentNames $names): void
    {
        $new = self::value($change->theirs);
        $old = null === $change->mine ? null : self::value($change->mine);
        $id = $change->state()->id;
        if (null === $old) {
            // Just created: only its condition is left to set.
            $old = ['label' => $new['label'], 'settings' => $new['settings'], 'condition' => null];
        }
        $object = fn (): string => $names->objectOfField($id);
        if ($new['label'] !== $old['label']) {
            $this->step($change, fn () => $this->metadata->relabelField($object(), $names->field($id), self::string($new['label'])));
        }
        if ($new['settings'] !== $old['settings']) {
            // Every setting that differs, one the new version left out back to its default.
            $type = self::string($new['type']);
            $wanted = self::keyed($new['settings']) + $this->fieldTypes->defaults($type);
            $current = self::keyed($old['settings']) + $this->fieldTypes->defaults($type);
            $changed = array_filter($wanted, static fn (mixed $value, string $key): bool => !\array_key_exists($key, $current) || $current[$key] !== $value, \ARRAY_FILTER_USE_BOTH);
            $this->step($change, fn () => $this->metadata->configureFieldSettings($object(), $names->field($id), $names->settings($type, $changed)));
        }
        if ($new['condition'] !== $old['condition']) {
            $condition = \is_array($new['condition']) ? $new['condition'] : null;
            $this->step($change, fn () => $this->metadata->configureFieldCondition(
                $object(),
                $names->field($id),
                null === $condition ? null : $names->field(self::string($condition['field'] ?? null)),
                null === $condition ? [] : array_values(array_filter(self::map($condition['values'] ?? []), is_string(...))),
            ));
        }
    }

    /**
     * Whether the field is required and unique as the new version says, in one of two passes: the
     * rules taken away, then those added.
     */
    private function changeRules(Change $change, CurrentNames $names, bool $adding): void
    {
        $rules = array_filter($change->rules(), static fn (bool $holds): bool => $holds === $adding);
        if ([] === $rules) {
            return;
        }
        $id = $change->state()->id;
        $this->step($change, fn () => $this->metadata->changeFieldRules($names->objectOfField($id), $names->field($id), $rules['required'] ?? null, $rules['unique'] ?? null));
    }

    /**
     * The field's restriction as the new version says, in one of two passes: those that loosen
     * it (lifted, or from reading down to writing), then those that tighten it.
     */
    private function restrict(Change $change, CurrentNames $names, bool $loosening): void
    {
        $restriction = static fn (?ItemState $state): ?FieldRestriction => null === $state || !\is_string($restricted = self::value($state)['restricted'] ?? null) ? null : FieldRestriction::from($restricted);
        $new = $restriction($change->theirs);
        $old = $restriction($change->mine);
        if ($new === $old) {
            return;
        }
        $loosens = null === $new || (FieldRestriction::Write === $new && FieldRestriction::Read === $old);
        if ($loosens !== $loosening) {
            return;
        }
        $id = $change->state()->id;
        $this->step($change, fn () => $this->metadata->restrictField($names->objectOfField($id), $names->field($id), $new));
    }

    private function changeObject(Change $change, CurrentNames $names): void
    {
        $new = self::value($change->theirs);
        $old = null === $change->mine
            ? ['label' => $new['label'], 'plural' => $new['plural'], 'label_field' => null, 'search' => null, 'unique_together' => []]
            : self::value($change->mine);
        $name = $names->object($change->state()->id);
        if ($new['label'] !== $old['label'] || $new['plural'] !== $old['plural']) {
            $this->step($change, fn () => $this->metadata->relabelObject($name, self::string($new['label']), self::string($new['plural'])));
        }
        if ($new['label_field'] !== $old['label_field']) {
            $this->step($change, fn () => $this->metadata->configureLabel($name, \is_string($new['label_field']) ? $names->field($new['label_field']) : null));
        }
        if ($new['search'] !== $old['search']) {
            $search = \is_array($new['search']) ? $new['search'] : ['handler' => null, 'fields' => null];
            $fields = \is_array($search['fields'] ?? null) ? array_values(array_map(static fn (mixed $id): string => $names->field(self::string($id)), $search['fields'])) : null;
            $this->step($change, fn () => $this->metadata->configureSearch($name, \is_string($search['handler'] ?? null) ? $search['handler'] : null, $fields));
        }
        $wanted = self::map($new['unique_together']);
        $current = self::map($old['unique_together']);
        foreach ($current as $set) {
            if (!\in_array($set, $wanted, true)) {
                $this->step($change, fn () => $this->metadata->removeUniqueTogether($name, array_values(array_map(static fn (mixed $id): string => $names->field(self::string($id)), self::map($set)))));
            }
        }
        foreach ($wanted as $set) {
            if (!\in_array($set, $current, true)) {
                $this->step($change, fn () => $this->metadata->addUniqueTogether($name, array_values(array_map(static fn (mixed $id): string => $names->field(self::string($id)), self::map($set)))));
            }
        }
    }

    /**
     * @return list<PackageItem>
     */
    private function saveView(Change $change, Package $theirs, CurrentNames $names): array
    {
        $new = self::value($change->theirs);
        $old = null === $change->mine ? null : self::value($change->mine);
        $items = [];
        // Another name, kind or object is another view: the old one goes.
        if (null !== $old && [$old['object'], $old['kind'], $old['name']] !== [$new['object'], $new['kind'], $new['name']]) {
            $this->step($change, fn () => $this->metadata->deleteView($names->object(self::string($old['object'])), ViewKind::from(self::string($old['kind'])), self::string($old['name'])));
            $this->forget($theirs->name(), $this->localId(ItemKind::View, $change->state()->id, $theirs->name()));
            $old = null;
        }
        $localId = $this->step($change, fn (): string => $this->metadata->saveView(
            $names->object(self::string($new['object'])),
            ViewKind::from(self::string($new['kind'])),
            self::string($new['name']),
            self::string($new['source']),
            true === $new['default'],
        ));
        if (null === $old) {
            // One the user deleted, back: its old record goes.
            $this->forget($theirs->name(), $this->localId(ItemKind::View, $change->state()->id, $theirs->name()));
            $items[] = $this->item($theirs, ItemKind::View, $change->state()->id, $localId);
        }

        return $items;
    }

    /**
     * @return list<PackageItem>
     */
    private function saveForm(Change $change, Package $theirs, CurrentNames $names): array
    {
        $new = self::value($change->theirs);
        $old = null === $change->mine ? null : self::value($change->mine);
        $name = self::string($new['name']);
        $definition = Yaml::dump($names->definition(self::map($new['definition'])), 10, 2);
        $localId = $this->step($change, fn (): string => $this->metadata->saveForm($name, $definition));
        if (null !== $old && $old['name'] !== $name) {
            $this->step($change, fn () => $this->metadata->deleteForm(self::string($old['name'])));
            $this->forget($theirs->name(), $this->localId(ItemKind::Form, $change->state()->id, $theirs->name()));
            $old = null;
        }

        if (null !== $old) {
            return [];
        }
        // One the user deleted, back: its old record goes.
        $this->forget($theirs->name(), $this->localId(ItemKind::Form, $change->state()->id, $theirs->name()));

        return [$this->item($theirs, ItemKind::Form, $change->state()->id, $localId)];
    }

    /**
     * A workflow the new version adds or changes: a new workflow, or the draft of the one the
     * package owns, renamed if it was. Never activated.
     *
     * @return list<PackageItem>
     */
    private function saveWorkflow(Change $change, Package $theirs, CurrentNames $names): array
    {
        $new = self::value($change->theirs);
        $name = self::string($new['name']);
        $description = \is_string($new['description']) ? $new['description'] : null;
        $definition = WorkflowReferences::toNames(self::map($new['definition']), $names->object(...), $names->workflow(...));
        $localId = null === $change->mine ? null : $this->localId(ItemKind::Workflow, $change->state()->id, $theirs->name());
        try {
            if (null !== $localId) {
                $this->workflows->draft($localId, $name, $description, $definition);

                return [];
            }
            $created = $this->workflows->create($name, $description, $definition);
        } catch (InvalidWorkflowSource $e) {
            throw UpgradeRefused::at($change->state()->document->path, $change->item(), new MessageList($e->located(), ' '));
        }
        // One the user deleted, back: its old record goes.
        $this->forget($theirs->name(), $this->localId(ItemKind::Workflow, $change->state()->id, $theirs->name()));

        return [$this->item($theirs, ItemKind::Workflow, $change->state()->id, $created)];
    }

    /**
     * A dashboard the new version adds or changes, under its new name if it was renamed.
     *
     * @return list<PackageItem>
     */
    private function saveDashboard(Change $change, Package $theirs, CurrentNames $names, RequiredItems $required): array
    {
        $new = self::value($change->theirs);
        $id = $change->state()->id;
        $name = self::string($new['name']);
        $roles = [];
        foreach ($this->items->itemsOf($theirs->name()) as $item) {
            if (ItemKind::Role === $item->getKind()) {
                $roles[$item->getItemId()] = $item->getLocalId();
            }
        }
        // As the new version names its own: saved by now.
        foreach ($theirs->documentsOf(DocumentKind::Role) as $role) {
            $roles[$role->id] = self::string($role->spec['name'] ?? null);
        }
        $definition = DashboardReferences::map(
            self::map($new['definition']),
            $names->object(...),
            static fn (string $role): string => $roles[$role] ?? $required->role($role) ?? throw new \LogicException(\sprintf('No role has the id "%s".', $role)),
        );
        $localId = $this->localId(ItemKind::Dashboard, $id, $theirs->name());
        $names->renameDashboard($id, $name);
        try {
            if (null !== $change->mine && null !== $localId) {
                $this->dashboards->save($localId, $name, $definition);

                return [];
            }
            $created = $this->dashboards->create($name, $definition);
        } catch (InvalidDashboardSource $e) {
            throw UpgradeRefused::at($change->state()->document->path, $change->item(), new MessageList($e->problems, ' '));
        }
        // One the user deleted, back: its old record goes.
        $this->forget($theirs->name(), $localId);

        return [$this->item($theirs, ItemKind::Dashboard, $id, $created)];
    }

    /**
     * Runs one step on a block; a refusal of the app is reported on its item.
     *
     * @template T
     *
     * @param callable(): T $step
     *
     * @return T
     */
    private function blockStep(Change $change, callable $step): mixed
    {
        $this->monitor->item($change->state()->kind, $change->state()->id);
        try {
            return $step();
        } catch (InvalidBlockSource $e) {
            throw UpgradeRefused::at($change->state()->document->path, $change->item(), new MessageList($e->problems, ' '));
        }
    }

    private function hasText(string $locale, string $key): bool
    {
        return array_any($this->translations->entries($locale), static fn (TranslationEntryDto $entry): bool => $key === $entry->key);
    }

    /**
     * The roles the new version adds or changes: their name, label, description and permissions,
     * then their children once every role exists. One the user deleted, changed by the new
     * version, is back.
     *
     * @param list<Change>      $changes
     * @param list<PackageItem> $created the items this upgrade has created so far: its new workflows among them
     *
     * @return array{list<PackageItem>, list<string|null>} the items to record, the local ids to forget
     */
    private function saveRoles(array $changes, Package $theirs, Package $mine, CurrentNames $names, RequiredItems $required, array $created): array
    {
        if ([] === $changes) {
            return [[], []];
        }
        // The package's roles as named now; each takes the new version's name once saved.
        $roleNames = [];
        foreach ([...$theirs->documentsOf(DocumentKind::Role), ...$mine->documentsOf(DocumentKind::Role)] as $role) {
            $roleNames[$role->id] = self::string($role->spec['name'] ?? null);
        }
        $workflowIds = [];
        foreach ($created as $item) {
            if (ItemKind::Workflow === $item->getKind()) {
                $workflowIds[$item->getItemId()] = $item->getLocalId();
            }
        }
        $targets = new RoleTargets(
            $names->object(...),
            static fn (string $id): array => [$names->objectOfField($id), $names->field($id)],
            fn (string $id): array => [
                $workflowIds[$id] ?? $this->localId(ItemKind::Workflow, $id, $theirs->name()) ?? $required->workflowUuid($id) ?? throw new \LogicException(\sprintf('No workflow has the id "%s".', $id)),
                $names->workflow($id),
            ],
            static function (string $id) use (&$roleNames, $required): string {
                return $roleNames[$id] ?? $required->role($id) ?? throw new \LogicException(\sprintf('No role has the id "%s".', $id));
            },
        );

        $items = [];
        $gone = [];
        foreach ($changes as $change) {
            $new = self::value($change->theirs);
            $old = null === $change->mine ? [] : self::value($change->mine);
            $current = null === $change->mine ? null : $this->localId(ItemKind::Role, $change->state()->id, $theirs->name());
            $this->roleStep($change, fn () => $this->roles->save($current, $old, $new, $targets));
            $name = self::string($new['name']);
            $roleNames[$change->state()->id] = $name;
            if ($current !== $name) {
                // New, back, or renamed: its item names it by its name.
                $gone[] = $this->localId(ItemKind::Role, $change->state()->id, $theirs->name());
                $items[] = $this->item($theirs, ItemKind::Role, $change->state()->id, $name);
            }
        }
        foreach ($changes as $change) {
            $this->roleStep($change, fn () => $this->roles->saveIncludes(null === $change->mine ? [] : self::value($change->mine), self::value($change->theirs), $targets));
        }

        return [$items, $gone];
    }

    /**
     * The sections the new version adds, changes or removes, then their places among the
     * workspace's; the objects it hides. What an admin arranged that the package can't say is
     * kept (see PackageNavigation).
     *
     * @param array<string, list<Change>> $sections by action
     * @param array<string, list<Change>> $hidden   by action
     * @param list<string>                $required the packages it requires
     * @param list<PackageItem>           $created  the items this upgrade has created so far
     *
     * @return array{list<PackageItem>, list<string|null>} the items to record, the local ids to forget
     */
    private function saveNavigation(array $sections, array $hidden, Package $theirs, CurrentNames $names, array $required, array $created): array
    {
        $saved = [...$sections['change'] ?? [], ...$sections['add'] ?? []];
        if ([] === $saved && [] === ($sections['remove'] ?? []) && [] === array_merge(...array_values($hidden))) {
            return [[], []];
        }
        $targets = $this->navigation->targets([$theirs->name(), ...$required], $created);
        $local = [];
        foreach ($this->items->itemsOf($theirs->name()) as $item) {
            if (ItemKind::Section === $item->getKind()) {
                $local[$item->getItemId()] = $item->getLocalId();
            }
        }
        $items = [];
        $gone = [];
        foreach ($sections['remove'] ?? [] as $change) {
            $id = $local[$change->state()->id] ?? null;
            if (null !== $id && null !== $change->mine) {
                $this->step($change, fn () => $this->navigation->delete($id));
            }
            $gone[] = $id;
            unset($local[$change->state()->id]);
        }
        foreach ($saved as $change) {
            $new = self::value($change->theirs);
            $current = null === $change->mine ? null : ($local[$change->state()->id] ?? null);
            $id = $this->step($change, fn (): string => $this->navigation->save($current, null === $change->mine ? [] : self::value($change->mine), $new, $targets, array_values($local)));
            if ($id !== $current) {
                // New, or back after the instance deleted it.
                $gone[] = $local[$change->state()->id] ?? null;
                $items[] = $this->item($theirs, ItemKind::Section, $change->state()->id, $id);
                $local[$change->state()->id] = $id;
            }
            $names->renameSection($change->state()->id, self::string($new['name']));
        }
        if ([] !== $saved) {
            $ordered = [];
            foreach ($theirs->documentsOf(DocumentKind::Navigation) as $navigation) {
                foreach (self::map($navigation->spec['sections'] ?? null) as $section) {
                    $id = $local[self::string(self::map($section)['id'] ?? null)] ?? null;
                    if (null !== $id) {
                        $ordered[] = $id;
                    }
                }
            }
            $this->navigation->place($ordered);
        }
        foreach ([...$hidden['change'] ?? [], ...$hidden['add'] ?? [], ...$hidden['remove'] ?? []] as $change) {
            $mine = null === $change->mine ? [] : array_values(array_filter(self::map($change->mine->value), is_string(...)));
            $wanted = null === $change->theirs ? [] : array_values(array_filter(self::map($change->theirs->value), is_string(...)));
            $this->step($change, fn () => $this->navigation->hide($mine, $wanted, $targets));
        }

        return [$items, $gone];
    }

    /**
     * Runs one change of a role; a refusal of the app's roles is reported on its item.
     */
    private function roleStep(Change $change, callable $step): void
    {
        try {
            $step();
        } catch (\InvalidArgumentException $e) {
            // The roles' messages are English only.
            throw UpgradeRefused::at($change->state()->document->path, $change->item(), $e->getMessage());
        }
    }

    /**
     * @param array<Change> $changes
     * @param list<string>  $enabled
     */
    private function translate(array $changes, CurrentNames $names, array $enabled, ?BlockNames $blockNames = null): void
    {
        foreach ($changes as $change) {
            $state = $change->state();
            $locale = self::string($state->extra['locale']);
            if (!\in_array($locale, $enabled, true) || !\is_string($state->value)) {
                continue;
            }
            $key = $names->translationKey(substr($state->id, \strlen($locale) + 1));
            $key = $blockNames?->keyToName($key) ?? $key;
            $text = $state->value;
            $this->step($change, fn () => $this->metadata->translate($locale, $key, $text));
        }
    }

    /**
     * Changes the app cannot make to an item it already has, or no longer has: an object or a
     * field archived here.
     *
     * @param list<Change> $changes
     * @param Package      $mine    what the instance holds of the package now
     *
     * @return list<Message>
     */
    private function unsupported(array $changes, Package $mine): array
    {
        $objects = [];
        foreach ($mine->documentsOf(DocumentKind::Object) as $object) {
            $objects[$object->id] = true;
        }
        foreach ($changes as $change) {
            if ('object' === $change->state()->kind && ChangeAction::Add === $change->action) {
                $objects[$change->state()->id] = true;
            }
        }
        $reasons = [];
        foreach ($changes as $change) {
            $kind = $change->state()->kind;
            $object = \in_array($kind, ['field', 'view'], true) ? self::value($change->state())['object'] ?? null : null;
            if ((ChangeAction::Change === $change->action && null === $change->mine && \in_array($kind, ['object', 'field'], true))
                || (ChangeAction::Remove !== $change->action && \is_string($object) && !isset($objects[$object]))) {
                $reasons[] = InstallRefused::located($change->state()->document->path, $change->item(), new Message('package.upgrade.unsupported.archived', 'it, or its object, was archived here: restore it first, or leave it as it was in this version.'));
                continue;
            }
            if ('block' === $kind && ChangeAction::Change === $change->action && null !== $change->mine && self::value($change->theirs)['name'] !== self::value($change->mine)['name']) {
                // Texts and layouts, the instance's too, place it by its name.
                $reasons[] = InstallRefused::located($change->state()->document->path, $change->item(), new Message('package.upgrade.block_renamed', 'its name changed: the name of a block is fixed once it exists.'));
                continue;
            }
            if (ChangeAction::Change !== $change->action || null === $change->mine || !\in_array($kind, ['object', 'field'], true)) {
                continue;
            }
            $new = self::value($change->theirs);
            $old = self::value($change->mine);
            if ('object' === $kind && PackageInstaller::keyType($new['key'] ?? null) !== PackageInstaller::keyType($old['key'] ?? null)) {
                // Never by hand either: the tables pointing at the object hold keys of its type.
                $reasons[] = InstallRefused::located($change->state()->document->path, $change->item(), new Message('package.upgrade.key_changed', 'its key changed from %from% to %to%: the key of an object is fixed once it exists.', ['from' => PackageInstaller::keyType($old['key'] ?? null)->value, 'to' => PackageInstaller::keyType($new['key'] ?? null)->value]));
                continue;
            }
            $what = match (true) {
                'field' === $kind && $new['object'] !== $old['object'] => new Message('package.upgrade.unsupported.moved', 'moved to another object'),
                'field' === $kind && $new['type'] !== $old['type'] => new Message('package.upgrade.unsupported.type', 'its type changed from %from% to %to%', ['from' => self::string($old['type']), 'to' => self::string($new['type'])]),
                'object' === $kind && $new['icon'] !== $old['icon'] => new Message('package.upgrade.unsupported.icon', 'its icon changed'),
                default => null,
            };
            if (null !== $what) {
                $reasons[] = InstallRefused::located($change->state()->document->path, $change->item(), new Message('package.upgrade.unsupported.refused', '%what%, which an upgrade cannot do yet: change it by hand first.', ['what' => $what]));
            }
        }

        return $reasons;
    }

    /**
     * New objects, forms and fields named like local ones the package does not own: refused
     * before anything changes, and shown by the preview. A field added here to one of the
     * package's objects is the instance's, and stays its own; the user renames it first.
     *
     * @param list<Change> $changes
     * @param Package      $mine    what the instance holds of the package now
     *
     * @return list<Message>
     */
    private function collisions(array $changes, Package $mine): array
    {
        $names = new CurrentNames($this->fieldTypes);
        $names->learn($mine);
        $reasons = [];
        $localWorkflows = null;
        $localRoles = null;
        $localSections = null;
        $localDashboards = null;
        foreach ($changes as $change) {
            $state = $change->state();
            $name = \is_array($state->value) && \is_string($state->value['name'] ?? null) ? $state->value['name'] : null;
            if (null === $name || ChangeAction::Remove === $change->action) {
                continue;
            }
            $renamed = ChangeAction::Change === $change->action && null !== $change->mine && self::value($change->mine)['name'] !== $name;
            if ('object' === $state->kind && (ChangeAction::Add === $change->action || $renamed) && ($this->registry->hasObject($name) || isset($this->registry->archivedObjects()[$name]))) {
                $reasons[] = InstallRefused::located($state->document->path, $change->item(), new Message('package.upgrade.object_taken', 'this instance already has an object "%name%".', ['name' => $name]));
            }
            if ('form' === $state->kind && (ChangeAction::Add === $change->action || $renamed) && $this->registry->hasForm($name)) {
                $reasons[] = InstallRefused::located($state->document->path, $change->item(), new Message('package.upgrade.form_taken', 'this instance already has a form "%name%".', ['name' => $name]));
            }
            if ('workflow' === $state->kind && (ChangeAction::Add === $change->action || $renamed) && isset(($localWorkflows ??= $this->localWorkflows($mine))[$name])) {
                $reasons[] = InstallRefused::located($state->document->path, $change->item(), new Message('package.upgrade.workflow_taken', 'this instance already has a workflow "%name%".', ['name' => $name]));
            }
            if ('section' === $state->kind && (ChangeAction::Add === $change->action || $renamed || null === $change->mine) && isset(($localSections ??= $this->localSections($mine))[$name])) {
                $reasons[] = InstallRefused::located($state->document->path, $change->item(), new Message('package.upgrade.section_taken', 'this instance already has a navigation section "%name%".', ['name' => $name]));
            }
            if ('dashboard' === $state->kind && (ChangeAction::Add === $change->action || $renamed || null === $change->mine) && isset(($localDashboards ??= $this->localDashboards($mine))[$name])) {
                $reasons[] = InstallRefused::located($state->document->path, $change->item(), new Message('package.upgrade.dashboard_taken', 'this instance already has a dashboard "%name%".', ['name' => $name]));
            }
            if ('block' === $state->kind && (ChangeAction::Add === $change->action || null === $change->mine) && $this->blocks->isTaken($name)) {
                $reasons[] = InstallRefused::located($state->document->path, $change->item(), new Message('package.upgrade.block_taken', 'this instance already has a block "%name%".', ['name' => $name]));
            }
            if ('role' === $state->kind && (ChangeAction::Add === $change->action || $renamed || null === $change->mine) && isset(($localRoles ??= $this->localRoles($mine))[$name])) {
                $reasons[] = InstallRefused::located($state->document->path, $change->item(), new Message('package.upgrade.role_taken', 'this instance already has a role "%name%".', ['name' => $name]));
            }
            $object = 'field' === $state->kind && (ChangeAction::Add === $change->action || $renamed) ? $names->ownedObject(self::string($state->value['object'] ?? null)) : null;
            if (null !== $object && !$names->ownsField(self::string($state->value['object'] ?? null), $name) && $this->registry->hasObject($object)) {
                $definition = $this->registry->getObject($object);
                if ($definition->hasField($name) || isset($definition->archivedFields[$name])) {
                    $reasons[] = InstallRefused::located($state->document->path, $change->item(), new Message('package.upgrade.field_taken', 'object "%object%" already has a field "%name%" of this instance: rename it first.', ['object' => $object, 'name' => $name]));
                }
            }
        }

        return $reasons;
    }

    /**
     * The names of the instance's workflows the package does not own.
     *
     * @return array<string, true>
     */
    private function localWorkflows(Package $mine): array
    {
        $owned = array_map(static fn (Document $workflow): mixed => $workflow->spec['name'] ?? null, $mine->documentsOf(DocumentKind::Workflow));
        $local = [];
        foreach ($this->workflows->all() as $workflow) {
            if (!\in_array($workflow->name, $owned, true)) {
                $local[$workflow->name] = true;
            }
        }

        return $local;
    }

    /**
     * The names of the instance's dashboards the package does not own.
     *
     * @return array<string, true>
     */
    private function localDashboards(Package $mine): array
    {
        $owned = array_map(static fn (Document $dashboard): mixed => $dashboard->spec['name'] ?? null, $mine->documentsOf(DocumentKind::Dashboard));
        $local = [];
        foreach ($this->dashboards->all() as $dashboard) {
            if (!\in_array($dashboard->name, $owned, true)) {
                $local[$dashboard->name] = true;
            }
        }

        return $local;
    }

    /**
     * The names of the instance's navigation sections the package does not own.
     *
     * @return array<string, true>
     */
    private function localSections(Package $mine): array
    {
        $owned = [];
        foreach ($mine->documentsOf(DocumentKind::Navigation) as $navigation) {
            foreach (self::map($navigation->spec['sections'] ?? null) as $section) {
                $owned[] = self::string(self::map($section)['name'] ?? null);
            }
        }

        return array_fill_keys(array_diff($this->navigation->names(), $owned), true);
    }

    /**
     * The names of the instance's roles the package does not own.
     *
     * @return array<string, true>
     */
    private function localRoles(Package $mine): array
    {
        $owned = array_map(static fn (Document $role): string => self::string($role->spec['name'] ?? null), $mine->documentsOf(DocumentKind::Role));

        return array_fill_keys(array_diff(array_keys($this->roles->all()), $owned), true);
    }

    /**
     * New fields, one naming another new field (a cascade, a junction) after it, the computed ones
     * last (PackageInstaller::creationRank()).
     *
     * @param list<Change> $changes
     *
     * @return list<Change>
     */
    private function inOrder(array $changes): array
    {
        $pending = [];
        foreach ($changes as $change) {
            $new = self::value($change->theirs);
            $dependencies = [];
            foreach ($this->fieldTypes->references(self::string($new['type']), self::keyed($new['settings'])) as $reference) {
                if (ReferenceKind::Field === $reference->kind) {
                    $dependencies[] = $reference->id;
                }
            }
            $pending[$change->state()->id] = [$change, $dependencies];
        }
        $ordered = [];
        while ([] !== $pending) {
            $ready = array_filter($pending, static fn (array $entry): bool => [] === array_intersect($entry[1], array_keys($pending)));
            if ([] === $ready) {
                [$change] = reset($pending);
                throw UpgradeRefused::at($change->state()->document->path, $change->item(), new Message('package.upgrade.field_cycle', 'Its settings and those of other new fields name each other in a cycle.'));
            }
            foreach ($ready as $id => [$change]) {
                $ordered[] = $change;
                unset($pending[$id]);
            }
        }
        $rank = static fn (Change $change): int => PackageInstaller::creationRank(self::string(self::value($change->theirs)['type']));
        usort($ordered, static fn (Change $a, Change $b): int => $rank($a) <=> $rank($b));

        return $ordered;
    }

    /**
     * Runs one change; a refusal of the app is reported on its item.
     *
     * @template T
     *
     * @param callable(): T $step
     *
     * @return T
     */
    private function step(Change $change, callable $step): mixed
    {
        $this->monitor->item($change->state()->kind, $change->state()->id);
        try {
            return $step();
        } catch (MetadataException $e) {
            throw UpgradeRefused::at($change->state()->document->path, $change->item(), $e->text());
        }
    }

    private static function record(string $id, string $object): Message
    {
        return new Message('package.upgrade.record', 'record %id% of "%object%"', ['id' => $id, 'object' => $object]);
    }

    private function item(Package $package, ItemKind $kind, string $itemId, string $localId): PackageItem
    {
        return new PackageItem(Uuid::v7(), $package->name(), $kind, $itemId, $localId);
    }

    private function forget(string $package, ?string $localId): void
    {
        if (null !== $localId) {
            $this->items->remove($package, [$localId]);
        }
    }

    private function localId(ItemKind $kind, string $itemId, string $package): ?string
    {
        foreach ($this->items->itemsOf($package) as $item) {
            if ($item->getKind() === $kind && $item->getItemId() === $itemId) {
                return $item->getLocalId();
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function value(?ItemState $state): array
    {
        $value = $state?->value;
        if (!\is_array($value)) {
            throw new \LogicException('An item of this kind holds a map.');
        }
        $map = [];
        foreach ($value as $key => $item) {
            $map[(string) $key] = $item;
        }

        return $map;
    }

    /**
     * A map of the package, keyed by strings: settings, as the catalog reads them.
     *
     * @return array<string, mixed>
     */
    private static function keyed(mixed $value): array
    {
        $keyed = [];
        foreach (\is_array($value) ? $value : [] as $key => $item) {
            $keyed[(string) $key] = $item;
        }

        return $keyed;
    }

    /**
     * @return array<mixed>
     */
    private static function map(mixed $value): array
    {
        return \is_array($value) ? $value : [];
    }

    private static function string(mixed $value): string
    {
        return \is_string($value) ? $value : throw new \LogicException('A value the checker requires is missing.');
    }
}
