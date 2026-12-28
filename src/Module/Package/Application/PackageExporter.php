<?php

declare(strict_types=1);

namespace App\Module\Package\Application;

use App\Module\Access\Contract\Permissions;
use App\Module\Block\Contract\Dto\BlockSource;
use App\Module\Block\Contract\PackagedBlocksInterface;
use App\Module\Dashboard\Contract\Dto\DashboardSource;
use App\Module\Dashboard\Contract\WorkspaceDashboardsInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\FormDefinitionDto;
use App\Module\Metadata\Contract\Dto\KeyType;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Dto\TranslationKey;
use App\Module\Metadata\Contract\Dto\ViewDefinitionDto;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\Exception\MetadataException;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Metadata\Contract\MetadataTranslationsInterface;
use App\Module\Metadata\Contract\WorkspaceNavigationInterface;
use App\Module\Package\Application\Command\ExportPackageCommand;
use App\Module\Package\Domain\Exception\InvalidExport;
use App\Module\Package\Domain\Model\ItemKind;
use App\Module\Package\Domain\Repository\PackageInstallationRepository;
use App\Module\Package\Domain\Repository\PackageItemRepository;
use App\Module\Workflow\Contract\Dto\WorkflowSource;
use App\Module\Workflow\Contract\Exception\InvalidWorkflowSource;
use App\Module\Workflow\Contract\PackagedWorkflowsInterface;
use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\FieldTypes\FieldOwner;
use Fedale\PackageFormat\FieldTypes\FieldTypeCatalog;
use Fedale\PackageFormat\FieldTypes\ReferenceKind;
use Fedale\PackageFormat\Format;
use Fedale\PackageFormat\Package;
use Fedale\PackageFormat\PackageChecker;
use Symfony\Component\Yaml\Yaml;

/**
 * Writes objects, their fields and views, forms and their translations, workflows, roles,
 * dashboards, blocks and sections of the navigation, as a package.
 *
 * Inside the app items point at each other by name; in a package, by id. The ids recorded by a
 * previous export of the same package are kept, so that an object or a field renamed since keeps
 * its id: an upgrade then knows it was renamed, not replaced.
 *
 * An item pointing at an object of another installed package makes the export require that
 * package: the reference is written with its id, and the package added to spec.requires. The
 * objects of another package are never exported: they belong to it.
 */
final class PackageExporter
{
    public function __construct(
        private readonly MetadataRegistryInterface $metadata,
        private readonly MetadataTranslationsInterface $translations,
        private readonly PackageItemRepository $items,
        private readonly FieldTypeCatalog $fieldTypes,
        private readonly PackageChecker $checker,
        private readonly SeedExporter $seedExporter,
        private readonly RequiredPackages $required,
        private readonly PackagedWorkflowsInterface $workflows,
        private readonly PackageRoles $roles,
        private readonly PackageNavigation $navigation,
        private readonly WorkspaceNavigationInterface $sections,
        private readonly WorkspaceDashboardsInterface $dashboards,
        private readonly PackagedBlocksInterface $blocks,
        private readonly PackageBlocks $blockNames,
        private readonly PackageInstallationRepository $installations,
    ) {
    }

    /**
     * @throws InvalidExport     a name, a version, or an item pointing outside the export
     * @throws MetadataException an object or a form does not exist
     */
    public function export(ExportPackageCommand $command): Package
    {
        if (1 !== preg_match(Format::NAME_PATTERN, $command->name)) {
            throw InvalidExport::invalidName($command->name);
        }
        if (1 !== preg_match(Format::VERSION_PATTERN, $command->version)) {
            throw InvalidExport::invalidVersion($command->version);
        }
        if ([] === $command->objects && [] === $command->forms && [] === $command->workflows && [] === $command->roles && [] === $command->sections && [] === $command->dashboards && [] === $command->blocks) {
            throw InvalidExport::nothingToExport();
        }

        $owners = $this->required->owners();
        // The package owning an object outside the export, when that is another one.
        $requirement = static fn (string $object): ?string => ($owners[$object] ?? $command->name) === $command->name ? null : $owners[$object];
        $objects = [];
        foreach (array_unique($command->objects) as $name) {
            $objects[$name] = $this->metadata->getObject($name);
            if (null !== $requirement($name)) {
                throw InvalidExport::ownedByAnother($name, (string) $requirement($name));
            }
        }
        $requires = [];
        $forms = [];
        foreach (array_unique($command->forms) as $name) {
            $form = $this->metadata->getForm($name);
            foreach ($form->root->objects() as $object) {
                if (!isset($objects[$object])) {
                    $requires[$requirement($object) ?? throw InvalidExport::formOutsideTheExport($name, $object)] = true;
                }
            }
            $forms[$name] = $form;
        }
        foreach ($objects as $object) {
            foreach ($object->fields as $field) {
                foreach ($this->fieldTypes->references($field->type, $field->settings) as $reference) {
                    if (ReferenceKind::Object === $reference->kind && !isset($objects[$reference->id])) {
                        $requires[$requirement($reference->id) ?? throw InvalidExport::outsideTheExport($object->name, $field->name.'.'.$reference->setting, $reference->id)] = true;
                    }
                }
            }
        }
        [$workflows, $calledElsewhere] = $this->exportedWorkflows($command, $objects, $requirement, $requires);
        $roles = $this->exportedRoles($command, $objects, $workflows, $requirement, $requires);
        $dashboards = $this->exportedDashboards($command, $objects, $roles, $requirement, $requires);
        $blocks = $this->exportedBlocks($command, $objects, $forms, $dashboards, $roles, $requires);
        $sections = $this->exportedSections($command, $objects, $forms, $dashboards, $requires);
        $requires = array_keys($requires);
        sort($requires);
        $requiredItems = $this->required->items($requires);
        $this->checkRequiredFields($objects, $forms, $requiredItems, $owners);

        // Every id first, so that a reference can point at an object exported after its own.
        $ids = new ItemIds($command->name, $this->items->itemsOf($command->name));
        $prefix = Format::idPrefix($command->name);
        $objectIds = [];
        $fieldIds = [];
        foreach ($objects as $name => $object) {
            $objectIds[$name] = $ids->of(ItemKind::Object, $object->id, $prefix.'.'.$name);
            foreach ($object->fields as $fieldName => $field) {
                $fieldIds[$name][$fieldName] = $ids->of(ItemKind::Field, $field->id, $objectIds[$name].'.'.$fieldName);
            }
        }
        // No object is in both: those of another package were refused above.
        $refs = new ItemReferences($objectIds + $requiredItems->objectIds(), $fieldIds + $requiredItems->fieldIds());
        $required = $this->required->packages($requires);

        $documents = [];
        foreach ($objects as $object) {
            $documents[] = $this->objectDocument($object, $refs);
            foreach ($object->views as $view) {
                $id = $ids->of(ItemKind::View, $view->id, \sprintf('%s.%s.%s', $refs->object($object->name), $view->kind->value, $view->name));
                $documents[] = $this->viewDocument($object, $view, $id, $refs);
            }
        }
        foreach ($forms as $form) {
            $documents[] = $this->formDocument($form, $ids->of(ItemKind::Form, $form->id, $prefix.'.'.$form->name), $refs);
        }
        $workflowIds = $calledElsewhere ? $requiredItems->workflowIds() : [];
        foreach ($workflows as $name => $workflow) {
            $workflowIds[$name] = $ids->of(ItemKind::Workflow, $workflow->id, $prefix.'.workflow.'.self::slug($name));
        }
        foreach ($workflows as $name => $workflow) {
            $documents[] = $this->workflowDocument($workflow, $workflowIds[$name], $refs, $workflowIds);
        }
        $roleIds = [];
        foreach ($roles as $name) {
            $roleIds[$name] = $ids->of(ItemKind::Role, $name, $prefix.'.role.'.self::roleSlug($name));
        }
        if ([] !== $roles) {
            $exportedWorkflows = [];
            foreach ($workflows as $name => $workflow) {
                $exportedWorkflows[$workflow->id] = $workflowIds[$name];
            }
            $documents = [...$documents, ...$this->roles->documents(
                $roleIds,
                $objectIds + $requiredItems->objectIds(),
                $fieldIds + $requiredItems->fieldIds(),
                $exportedWorkflows + $requiredItems->workflowIdsByUuid(),
                $roleIds + $requiredItems->roleIds(),
            )];
        }
        $dashboardIds = [];
        foreach ($dashboards as $id => $dashboard) {
            $dashboardIds[$id] = $ids->of(ItemKind::Dashboard, $id, $prefix.'.dashboard.'.$dashboard->name);
            $documents[] = self::dashboardDocument($dashboard, $dashboardIds[$id], $refs, $roleIds + $requiredItems->roleIds());
        }
        $blockNames = $this->blockNames->names($requires)->with([
            'object' => array_flip($objectIds),
            'field' => self::fieldNames($fieldIds),
            'view' => self::gridNames($objects, static fn (ViewDefinitionDto $view, string $object): string => $ids->of(ItemKind::View, $view->id, \sprintf('%s.%s.%s', $objectIds[$object], $view->kind->value, $view->name))),
            'form' => array_column(array_map(static fn (FormDefinitionDto $form): array => [$ids->of(ItemKind::Form, $form->id, $prefix.'.'.$form->name), $form->name], $forms), 1, 0),
            'dashboard' => array_column(array_map(static fn (string $id): array => [$dashboardIds[$id], $dashboards[$id]->name], array_keys($dashboards)), 1, 0),
            'role' => array_flip($roleIds),
        ]);
        foreach ($blocks as $id => $block) {
            $documents[] = PackageBlocks::document($block, $ids->of(ItemKind::Block, $id, $prefix.'.block.'.$block->name), $blockNames);
        }
        $sectionNames = [];
        if ([] !== $sections) {
            // What the items may open: the exported objects, views and forms by their new ids,
            // and those of the packages required.
            $targets = $this->navigation->targets($requires);
            $sectionIds = [];
            foreach ($sections as $id => $name) {
                $sectionIds[$id] = $ids->of(ItemKind::Section, $id, $prefix.'.navigation.'.$name);
                $sectionNames[] = $name;
            }
            foreach ($objects as $name => $object) {
                $targets['object'][$objectIds[$name]] = $object->id;
                foreach ($object->views as $view) {
                    $targets['view'][$ids->of(ItemKind::View, $view->id, \sprintf('%s.%s.%s', $objectIds[$name], $view->kind->value, $view->name))] = $view->id;
                }
            }
            foreach ($forms as $form) {
                $targets['form'][$ids->of(ItemKind::Form, $form->id, $prefix.'.'.$form->name)] = $form->id;
            }
            foreach ($dashboardIds as $id => $dashboardId) {
                $targets['dashboard'][$dashboardId] = $id;
            }
            $navigation = $this->navigation->document($command->name, $sectionIds, $targets, array_values($objectIds));
            if (null !== $navigation) {
                $documents[] = $navigation;
            }
        }
        $documents = [...$documents, ...$this->translationDocuments($prefix, $objects, $forms, $sectionNames, self::dashboardNames($dashboards), $blocks, $blockNames)];
        [$seeds, $files] = $this->seedExporter->export($prefix, $objects, $command->seeds, $refs, [] === $command->seeds && [] === $command->samples ? [] : $this->required->seededKeys($required, $requiredItems), $command->samples, $this->loadedSamples());
        $documents = [...$documents, ...$seeds];

        $package = new Package($this->manifest($command, $documents, $this->required->constraints($command->name, $requires)), $documents, null, $files);
        $problems = $this->checker->check($package, $required);
        if ([] !== $problems) {
            throw InvalidExport::brokenPackage(array_map(strval(...), $problems));
        }
        $this->items->add($ids->newItems());

        return $package;
    }

    /**
     * @return array<string, true> the ids of the records here that are samples of an installed package
     */
    private function loadedSamples(): array
    {
        $ids = [];
        foreach ($this->installations->all() as $installation) {
            foreach ($installation->getSamples() ?? [] as $samples) {
                $ids += array_fill_keys(array_column($samples, 'id'), true);
            }
        }

        return $ids;
    }

    /**
     * What this instance holds of an installed package, written as the package would be: the
     * objects, fields, views, forms, workflows, roles, dashboards and blocks it owns, under the ids recorded when it
     * was installed, and their translations. Nothing is recorded. A field the user added to one of
     * its objects is left out, and so is a right an admin gave one of its roles that no id names
     * (PackageRoles); a reference the user pointed at an item it does not own is "local:<name>", which
     * no id of a package equals. A reference to an item of a package it requires is written with
     * that item's id, as the package itself writes it.
     *
     * @param list<string>|null $requires the packages it requires; null for those its installed
     *                                    version requires (an install passes them: its installation
     *                                    is not recorded yet)
     */
    public function ownedState(string $package, ?array $requires = null): Package
    {
        $owned = [];
        foreach ($this->items->itemsOf($package) as $item) {
            $owned[$item->getKind()->value][$item->getLocalId()] = $item->getItemId();
        }

        $objects = [];
        $objectIds = [];
        $fieldIds = [];
        foreach ($this->metadata->allObjects() as $name => $object) {
            if (!isset($owned[ItemKind::Object->value][$object->id])) {
                continue;
            }
            $objects[$name] = $object;
            $objectIds[$name] = $owned[ItemKind::Object->value][$object->id];
            foreach ($object->fields as $fieldName => $field) {
                if (isset($owned[ItemKind::Field->value][$field->id])) {
                    $fieldIds[$name][$fieldName] = $owned[ItemKind::Field->value][$field->id];
                }
            }
        }
        // The package's own items win: the checker has made sure no id is in both.
        $required = $this->required->items($requires ?? $this->required->requiredBy($package));
        $refs = new ItemReferences($objectIds + $required->objectIds(), $fieldIds + $required->fieldIds(), strict: false);

        $documents = [];
        foreach ($objects as $name => $object) {
            $documents[] = $this->objectDocument($object, $refs, array_keys($fieldIds[$name] ?? []));
            foreach ($object->views as $view) {
                if (isset($owned[ItemKind::View->value][$view->id])) {
                    $documents[] = $this->viewDocument($object, $view, $owned[ItemKind::View->value][$view->id], $refs);
                }
            }
        }
        $forms = [];
        foreach ($this->metadata->allForms() as $name => $form) {
            if (isset($owned[ItemKind::Form->value][$form->id])) {
                $forms[$name] = $form;
                $documents[] = $this->formDocument($form, $owned[ItemKind::Form->value][$form->id], $refs);
            }
        }
        $ownedDashboards = $owned[ItemKind::Dashboard->value] ?? [];
        $dashboards = [] === $ownedDashboards ? [] : array_intersect_key($this->dashboards->all(), $ownedDashboards);
        foreach ($dashboards as $id => $dashboard) {
            $documents[] = self::dashboardDocument($dashboard, $ownedDashboards[$id], $refs, ($owned[ItemKind::Role->value] ?? []) + $required->roleIds());
        }
        $ownedBlocks = $owned[ItemKind::Block->value] ?? [];
        $blocks = $this->blockNames->owned($ownedBlocks);
        $blockNames = [] === $blocks ? new BlockNames([]) : $this->blockNames->names([...($requires ?? $this->required->requiredBy($package)), $package]);
        foreach ($blocks as $id => $block) {
            $documents[] = PackageBlocks::document($block, $ownedBlocks[$id], $blockNames);
        }
        // Its sections, in the workspace's order; the items naming what it and its requirements own.
        $requiredNames = $requires ?? $this->required->requiredBy($package);
        $navigation = $this->navigation->document(
            $package,
            $owned[ItemKind::Section->value] ?? [],
            $this->navigation->targets([$package, ...$requiredNames]),
            array_values($objectIds),
        );
        $sectionNames = null === $navigation ? [] : array_map(static fn (mixed $section): mixed => \is_array($section) ? $section['name'] ?? null : null, \is_array($navigation->spec['sections'] ?? null) ? $navigation->spec['sections'] : []);
        $documents = [...$documents, ...$this->translationDocuments(Format::idPrefix($package), $objects, $forms, array_values(array_filter($sectionNames, is_string(...))), self::dashboardNames($dashboards), $blocks, $blockNames)];
        if (null !== $navigation) {
            $documents[] = $navigation;
        }
        // Its workflows as their current definition reads (an admin's draft, else the active one).
        $ownedWorkflows = $owned[ItemKind::Workflow->value] ?? [];
        $sources = array_intersect_key($this->workflows->all(), $ownedWorkflows);
        $workflowIds = $required->workflowIds();
        foreach ($sources as $id => $workflow) {
            $workflowIds[$workflow->name] = $ownedWorkflows[$id];
        }
        foreach ($sources as $id => $workflow) {
            $documents[] = $this->workflowDocument($workflow, $ownedWorkflows[$id], $refs, $workflowIds);
        }
        // Its roles, by name (their local id): one renamed by hand is no longer the package's.
        $ownedRoles = $owned[ItemKind::Role->value] ?? [];
        if ([] !== $ownedRoles) {
            $documents = [...$documents, ...$this->roles->documents(
                $ownedRoles,
                $objectIds + $required->objectIds(),
                $fieldIds + $required->fieldIds(),
                $ownedWorkflows + $required->workflowIdsByUuid(),
                $ownedRoles + $required->roleIds(),
            )];
        }

        return new Package(new Document(DocumentKind::Package, $package, [], Format::MANIFEST), $documents);
    }

    /**
     * The workflows named, by name: each readable, the package's own (never another installed
     * package's), every object it names exported or required, every workflow it calls exported
     * or another package's, which the export then requires.
     *
     * @param array<string, ObjectDefinitionDto> $objects     the exported objects
     * @param \Closure(string): ?string          $requirement the package owning an object outside the export
     * @param array<string, true>                $requires    the packages required, added to
     *
     * @return array{array<string, WorkflowSource>, bool} the workflows by name; whether one calls another package's
     *
     * @throws InvalidExport
     */
    private function exportedWorkflows(ExportPackageCommand $command, array $objects, \Closure $requirement, array &$requires): array
    {
        if ([] === $command->workflows) {
            return [[], false];
        }
        $byName = [];
        foreach ($this->workflows->all() as $workflow) {
            $byName[$workflow->name] = $workflow;
        }
        $owners = $this->required->workflowOwners();
        $workflows = [];
        foreach (array_unique($command->workflows) as $name) {
            $workflow = $byName[$name] ?? throw InvalidExport::noWorkflow($name);
            if (($owners[$name] ?? $command->name) !== $command->name) {
                throw InvalidExport::workflowOwnedByAnother($name, $owners[$name]);
            }
            try {
                $this->workflows->canonical($workflow->definition);
            } catch (InvalidWorkflowSource $e) {
                throw InvalidExport::brokenWorkflow($name, $e->getMessage());
            }
            $workflows[$name] = $workflow;
        }
        $elsewhere = false;
        foreach ($workflows as $name => $workflow) {
            $named = WorkflowReferences::of($workflow->definition);
            foreach ($named['objects'] as $object) {
                if (!isset($objects[$object])) {
                    $requires[$requirement($object) ?? throw InvalidExport::workflowOutsideTheExport($name, \sprintf('object "%s"', $object))] = true;
                }
            }
            foreach ($named['workflows'] as $called) {
                if (!isset($workflows[$called])) {
                    $owner = $owners[$called] ?? null;
                    if (null === $owner || $owner === $command->name) {
                        throw InvalidExport::workflowOutsideTheExport($name, \sprintf('workflow "%s"', $called));
                    }
                    $requires[$owner] = true;
                    $elsewhere = true;
                }
            }
        }

        return [$workflows, $elsewhere];
    }

    /**
     * The roles named, by name: each a role of the workspace, none another installed package's,
     * every right it gives on an object, a restricted field or a workflow exported or of another package (which
     * the export then requires), every role it includes exported or another package's. A right
     * no package can give (an admin.* permission, one on a local item) refuses it: an export
     * leaving it out would give less than the role does here, silently.
     *
     * @param array<string, ObjectDefinitionDto> $objects     the exported objects
     * @param array<string, WorkflowSource>      $workflows   the exported workflows, by name
     * @param \Closure(string): ?string          $requirement the package owning an object outside the export
     * @param array<string, true>                $requires    the packages required, added to
     *
     * @return list<string> the roles, by name
     *
     * @throws InvalidExport
     */
    private function exportedRoles(ExportPackageCommand $command, array $objects, array $workflows, \Closure $requirement, array &$requires): array
    {
        if ([] === $command->roles) {
            return [];
        }
        $all = $this->roles->all();
        $roleOwners = $this->required->roleOwners();
        $roles = array_values(array_unique($command->roles));
        foreach ($roles as $name) {
            if (!\array_key_exists($name, $all)) {
                throw InvalidExport::noRole($name);
            }
            if (($roleOwners[$name] ?? $command->name) !== $command->name) {
                throw InvalidExport::roleOwnedByAnother($name, $roleOwners[$name]);
            }
        }
        $byId = $this->workflows->all();
        $workflowOwners = $this->required->workflowOwners();
        foreach ($roles as $name) {
            foreach ($this->roles->permissionsOf($name) as $permission) {
                $workflowId = Permissions::workflowOf($permission);
                if (null !== $workflowId) {
                    $workflow = $byId[$workflowId]->name ?? null;
                    if (null === $workflow || isset($workflows[$workflow])) {
                        // The permission of a workflow deleted since gives nothing.
                        continue;
                    }
                    $owner = $workflowOwners[$workflow] ?? null;
                    $requires[null === $owner || $owner === $command->name ? throw InvalidExport::roleOutsideTheExport($name, \sprintf('the run of workflow "%s"', $workflow)) : $owner] = true;
                    continue;
                }
                $field = Permissions::fieldOf($permission);
                if (null !== $field) {
                    // A restricted field's: its object exported, or another package's.
                    if (!isset($objects[$field[0]])) {
                        $requires[$requirement($field[0]) ?? throw InvalidExport::roleOutsideTheExport($name, \sprintf('"%s" on field "%s" of object "%s"', $field[2]->value, $field[1], $field[0]))] = true;
                    }
                    continue;
                }
                // share too: not in the package (PackageRoles), still a record permission of its object.
                if (1 === preg_match('/^record\.(.+)\.(read|create|update|delete|share)$/', $permission, $match)) {
                    if (!isset($objects[$match[1]])) {
                        $requires[$requirement($match[1]) ?? throw InvalidExport::roleOutsideTheExport($name, \sprintf('"%s" on the records of object "%s"', $match[2], $match[1]))] = true;
                    }
                    continue;
                }
                throw InvalidExport::roleOutsideTheExport($name, \sprintf('permission "%s"', $permission));
            }
            foreach ($this->roles->childRolesOf($name) as $child) {
                if (\in_array($child, $roles, true)) {
                    continue;
                }
                $owner = $roleOwners[$child] ?? null;
                $requires[null === $owner || $owner === $command->name ? throw InvalidExport::roleOutsideTheExport($name, \sprintf('role "%s"', $child)) : $owner] = true;
            }
        }

        return $roles;
    }

    /**
     * The dashboards named, by name: each one of the workspace, none another installed package's,
     * every object and every role it names exported or another package's, which the export then
     * requires.
     *
     * @param array<string, ObjectDefinitionDto> $objects     the exported objects
     * @param list<string>                       $roles       the exported roles
     * @param \Closure(string): ?string          $requirement the package owning an object outside the export
     * @param array<string, true>                $requires    the packages required, added to
     *
     * @return array<string, DashboardSource> by id here
     *
     * @throws InvalidExport
     */
    private function exportedDashboards(ExportPackageCommand $command, array $objects, array $roles, \Closure $requirement, array &$requires): array
    {
        if ([] === $command->dashboards) {
            return [];
        }
        $byName = [];
        foreach ($this->dashboards->all() as $dashboard) {
            $byName[$dashboard->name] = $dashboard;
        }
        $owners = $this->required->localOwners(ItemKind::Dashboard);
        $roleOwners = $this->required->roleOwners();
        $dashboards = [];
        foreach (array_unique($command->dashboards) as $name) {
            $dashboard = $byName[$name] ?? throw InvalidExport::noDashboard($name);
            if (($owners[$dashboard->id] ?? $command->name) !== $command->name) {
                throw InvalidExport::dashboardOwnedByAnother($name, $owners[$dashboard->id]);
            }
            $named = DashboardReferences::of($dashboard->definition);
            foreach ($named['objects'] as $object) {
                if (!isset($objects[$object])) {
                    $requires[$requirement($object) ?? throw InvalidExport::dashboardOutsideTheExport($name, \sprintf('object "%s"', $object))] = true;
                }
            }
            foreach ($named['roles'] as $role) {
                if (!\in_array($role, $roles, true)) {
                    $owner = $roleOwners[$role] ?? null;
                    $requires[null === $owner || $owner === $command->name ? throw InvalidExport::dashboardOutsideTheExport($name, \sprintf('role "%s"', $role)) : $owner] = true;
                }
            }
            $dashboards[$dashboard->id] = $dashboard;
        }

        return $dashboards;
    }

    /**
     * The blocks named, by name: each one of the workspace, none another installed package's; what
     * they open, the roles and rights that say who sees them, and the blocks they place, exported or another
     * package's, which the export then requires. So are the blocks the exported layouts place.
     *
     * @param array<string, ObjectDefinitionDto> $objects    the exported objects
     * @param array<string, FormDefinitionDto>   $forms      the exported forms
     * @param array<string, DashboardSource>     $dashboards the exported dashboards, by id
     * @param list<string>                       $roles      the exported roles
     * @param array<string, true>                $requires   the packages required, added to
     *
     * @return array<string, BlockSource> by id here
     *
     * @throws InvalidExport
     */
    private function exportedBlocks(ExportPackageCommand $command, array $objects, array $forms, array $dashboards, array $roles, array &$requires): array
    {
        $byName = array_column(array_map(static fn (BlockSource $block): array => [$block->name, $block], $this->blocks->all()), 1, 0);
        $owners = $this->required->localOwners(ItemKind::Block);
        $another = static fn (?string $owner): ?string => $owner === $command->name ? null : $owner;
        $blocks = [];
        foreach (array_unique($command->blocks) as $name) {
            $block = $byName[$name] ?? throw InvalidExport::noBlock($name);
            if (null !== $owner = $another($owners[$block->id] ?? null)) {
                throw InvalidExport::blockOwnedByAnother($name, $owner);
            }
            $blocks[$block->id] = $block;
        }

        $place = function (string $where, string $text) use ($blocks, $byName, $owners, $another, &$requires): void {
            foreach (ViewDefinitionDto::blockTokens($text) as $name) {
                $block = $byName[$name] ?? null;
                if ($this->blocks->isBuiltIn($name) || (null !== $block && isset($blocks[$block->id]))) {
                    continue;
                }
                $requires[(null === $block ? null : $another($owners[$block->id] ?? null)) ?? throw InvalidExport::blockNotExported($where, $name)] = true;
            }
        };
        foreach ($objects as $object) {
            foreach ($object->views as $view) {
                if (ViewKind::Form === $view->kind) {
                    $place(\sprintf('Form view "%s/%s"', $object->name, $view->name), $view->source);
                }
            }
        }
        foreach ($forms as $form) {
            $place(\sprintf('Form "%s"', $form->name), $form->root->layout ?? '');
        }
        if ([] === $blocks) {
            return [];
        }

        $exported = [
            'object' => array_fill_keys(array_keys($objects), true),
            'form' => array_fill_keys(array_keys($forms), true),
            'dashboard' => array_fill_keys(self::dashboardNames($dashboards), true),
            'role' => array_fill_keys($roles, true),
        ];
        $elsewhere = $this->ownersByName();
        foreach ($blocks as $block) {
            // With no id known, each name is asked for.
            (new BlockNames([]))->toIds($block->definition, static function (string $kind, string $name) use ($block, $exported, $elsewhere, $another, &$requires): string {
                // A view or a field comes with its object.
                $owned = \in_array($kind, ['view', 'field'], true) ? isset($exported['object'][explode('.', $name, 2)[0]]) : isset($exported[$kind][$name]);
                if (!$owned) {
                    $requires[$another($elsewhere[$kind][$name] ?? null) ?? throw InvalidExport::blockOutsideTheExport($block->name, 'workflow' === $kind ? 'the right to run a workflow' : \sprintf('%s "%s"', $kind, $name))] = true;
                }

                return $name;
            });
            $place(\sprintf('Block "%s"', $block->name), \is_string($block->definition['text'] ?? null) ? $block->definition['text'] : '');
        }

        return $blocks;
    }

    /**
     * The installed package owning each item a block may name, by the item's name.
     *
     * @return array<string, array<string, string>> kind => name => package name
     */
    private function ownersByName(): array
    {
        $owners = [];
        foreach ($this->installations->all() as $installation) {
            foreach ($this->blockNames->names([$installation->getName()])->all() as $kind => $names) {
                $owners[$kind] = ($owners[$kind] ?? []) + array_fill_keys($names, $installation->getName());
            }
        }

        return $owners;
    }

    /**
     * @param array<string, array<string, string>> $fieldIds object name => field name => id
     *
     * @return array<string, string> id => "object.field"
     */
    private static function fieldNames(array $fieldIds): array
    {
        $names = [];
        foreach ($fieldIds as $object => $fields) {
            foreach ($fields as $field => $id) {
                $names[$id] = $object.'.'.$field;
            }
        }

        return $names;
    }

    /**
     * @param array<string, ObjectDefinitionDto>          $objects
     * @param \Closure(ViewDefinitionDto, string): string $id
     *
     * @return array<string, string> id => "object.view", of the grid views
     */
    private static function gridNames(array $objects, \Closure $id): array
    {
        $names = [];
        foreach ($objects as $object) {
            foreach ($object->views as $view) {
                if (ViewKind::Grid === $view->kind) {
                    $names[$id($view, $object->name)] = $object->name.'.'.$view->name;
                }
            }
        }

        return $names;
    }

    /**
     * @param array<string, DashboardSource> $dashboards
     *
     * @return list<string>
     */
    private static function dashboardNames(array $dashboards): array
    {
        return array_values(array_map(static fn (DashboardSource $dashboard): string => $dashboard->name, $dashboards));
    }

    /**
     * A dashboard's document: its objects and roles as ids (one the package does not own, in an
     * installed package's state, is "local:<name>").
     *
     * @param array<string, string> $roleIds role name => id
     */
    private static function dashboardDocument(DashboardSource $dashboard, string $id, ItemReferences $refs, array $roleIds): Document
    {
        return new Document(DocumentKind::Dashboard, $id, [
            'name' => $dashboard->name,
            'definition' => DashboardReferences::map(
                $dashboard->definition,
                static fn (string $object): string => $refs->object($object),
                static fn (string $role): string => $roleIds[$role] ?? ItemReferences::LOCAL.$role,
            ),
        ], \sprintf('dashboards/%s.yaml', $dashboard->name));
    }

    /**
     * The sections named, by name: each one of the navigation, none another installed package's,
     * every item in it exported or of another package, which the export then requires.
     *
     * @param array<string, ObjectDefinitionDto> $objects    the exported objects
     * @param array<string, FormDefinitionDto>   $forms      the exported forms
     * @param array<string, DashboardSource>     $dashboards the exported dashboards, by id
     * @param array<string, true>                $requires   the packages required, added to
     *
     * @return array<string, string> the sections: id here => name, in the navigation's order
     *
     * @throws InvalidExport
     */
    private function exportedSections(ExportPackageCommand $command, array $objects, array $forms, array $dashboards, array &$requires): array
    {
        if ([] === $command->sections) {
            return [];
        }
        $byName = [];
        foreach ($this->sections->sections() as $section) {
            $byName[$section->name] = $section;
        }
        $sectionOwners = $this->required->localOwners(ItemKind::Section);
        $owners = [
            'object' => $this->required->localOwners(ItemKind::Object),
            'view' => $this->required->localOwners(ItemKind::View),
            'form' => $this->required->localOwners(ItemKind::Form),
            'dashboard' => $this->required->localOwners(ItemKind::Dashboard),
        ];
        $exported = ['object' => [], 'view' => [], 'form' => [], 'dashboard' => array_fill_keys(array_keys($dashboards), true)];
        foreach ($objects as $object) {
            $exported['object'][$object->id] = true;
            foreach ($object->views as $view) {
                $exported['view'][$view->id] = true;
            }
        }
        foreach ($forms as $form) {
            $exported['form'][$form->id] = true;
        }
        $names = [];
        foreach ($this->metadata->allObjects() as $object) {
            $names['object'][$object->id] = 'object "'.$object->name.'"';
            foreach ($object->views as $view) {
                $names['view'][$view->id] = \sprintf('view "%s/%s"', $object->name, $view->name);
            }
        }
        foreach ($this->metadata->allForms() as $form) {
            $names['form'][$form->id] = 'form "'.$form->name.'"';
        }
        foreach ($this->dashboards->all() as $dashboard) {
            $names['dashboard'][$dashboard->id] = 'dashboard "'.$dashboard->name.'"';
        }

        $sections = [];
        foreach (array_unique($command->sections) as $name) {
            $section = $byName[$name] ?? throw InvalidExport::noSection($name);
            if (($sectionOwners[$section->id] ?? $command->name) !== $command->name) {
                throw InvalidExport::sectionOwnedByAnother($name, $sectionOwners[$section->id]);
            }
            if ([] === $section->items) {
                throw InvalidExport::emptySection($name);
            }
            foreach ($section->items as $item) {
                $kind = $item->kind->value;
                if (isset($exported[$kind][$item->targetId])) {
                    continue;
                }
                $owner = $owners[$kind][$item->targetId] ?? null;
                $requires[null === $owner || $owner === $command->name ? throw InvalidExport::sectionOutsideTheExport($name, $names[$kind][$item->targetId] ?? $kind) : $owner] = true;
            }
            $sections[$section->id] = $name;
        }
        // In the navigation's order, whatever the order named.
        $ordered = [];
        foreach ($byName as $section) {
            if (isset($sections[$section->id])) {
                $ordered[$section->id] = $section->name;
            }
        }

        return $ordered;
    }

    /**
     * A role's name as the last segment of its id: ROLE_SALES is sales.
     */
    private static function roleSlug(string $name): string
    {
        $slug = strtolower(substr($name, \strlen('ROLE_')));

        return ctype_digit($slug[0]) ? 'r_'.$slug : $slug;
    }

    /**
     * A workflow's document: its objects, and the workflows it calls, as ids (a reference to
     * an item the package does not own, in an installed package's state, is "local:<name>"; the
     * object of a link, its name).
     *
     * @param array<string, string> $workflowIds workflow name => id
     */
    private function workflowDocument(WorkflowSource $workflow, string $id, ItemReferences $refs, array $workflowIds): Document
    {
        $spec = ['name' => $workflow->name];
        if (null !== $workflow->description) {
            $spec['description'] = $workflow->description;
        }
        $spec['definition'] = WorkflowReferences::map(
            $workflow->definition,
            static fn (string $object): string => $refs->object($object),
            static fn (string $called): string => $workflowIds[$called] ?? ItemReferences::LOCAL.$called,
            static fn (string $linked): string => $refs->linkedObject($linked),
        );
        $segments = explode('.', $id);

        return new Document(DocumentKind::Workflow, $id, $spec, \sprintf('workflows/%s.yaml', end($segments)));
    }

    /**
     * A workflow's name as the last segment of its id: "Remind overdue" is remind_overdue.
     */
    private static function slug(string $name): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $name) ?: $name)), '_');

        return '' === $slug ? 'workflow' : (ctype_digit($slug[0]) ? 'w_'.$slug : $slug);
    }

    /**
     * @param list<string>|null $fields the fields written, by name; null for every one
     */
    private function objectDocument(ObjectDefinitionDto $object, ItemReferences $refs, ?array $fields = null): Document
    {
        $spec = ['name' => $object->name, 'label' => $object->labelSingular, 'plural' => $object->labelPlural];
        if (null !== $object->icon) {
            $spec['icon'] = $object->icon;
        }
        // A UUID key is the format's default: left out, an export reads as before 2.4.
        if (KeyType::Uuid !== $object->keyType) {
            $spec['key'] = $object->keyType->value;
        }
        if (null !== $object->labelField) {
            $spec['label_field'] = $refs->field($object->name, $object->labelField);
        }
        if (null !== $object->searchHandler || null !== $object->searchFields) {
            $spec['search'] = [
                'handler' => $object->searchHandler,
                'fields' => null === $object->searchFields ? null : array_map(static fn (string $field): string => $refs->field($object->name, $field), $object->searchFields),
            ];
        }
        if ([] !== $object->uniqueTogether) {
            $spec['unique_together'] = array_map(
                static fn (array $set): array => array_map(static fn (string $field): string => $refs->field($object->name, $field), $set),
                $object->uniqueTogether,
            );
        }
        $written = null === $fields ? $object->fields : array_intersect_key($object->fields, array_flip($fields));
        // The system fields last, as the object lists them. Written as any field: forms, views and
        // conditions may name them, and installing one takes the system field over.
        uasort($written, static fn (FieldDefinitionDto $a, FieldDefinitionDto $b): int => [$a->isSystem, $a->position] <=> [$b->isSystem, $b->position]);
        $spec['fields'] = array_values(array_map(fn (FieldDefinitionDto $field): array => $this->fieldSpec($object, $field, $refs), $written));

        return new Document(DocumentKind::Object, $refs->object($object->name), $spec, \sprintf('objects/%s.yaml', $object->name));
    }

    /**
     * @return array<string, mixed>
     */
    private function fieldSpec(ObjectDefinitionDto $object, FieldDefinitionDto $field, ItemReferences $refs): array
    {
        $spec = ['id' => $refs->field($object->name, $field->name), 'name' => $field->name, 'type' => $field->type, 'label' => $field->label];
        // Only what differs from the defaults: a package stays short enough to read and edit.
        if ($field->isRequired) {
            $spec['required'] = true;
        }
        if ($field->isUnique) {
            $spec['unique'] = true;
        }
        if (null !== $field->restriction) {
            $spec['restricted'] = $field->restriction->value;
        }
        $settings = $this->fieldTypes->withoutDefaults($field->type, $this->settings($object, $field, $refs));
        if ([] !== $settings) {
            $spec['settings'] = $settings;
        }
        if (null !== $field->condition) {
            $spec['condition'] = ['field' => $refs->field($object->name, $field->condition->field), 'values' => $field->condition->values];
        }

        return $spec;
    }

    /**
     * The settings of a field, those naming an object or a field turned into ids.
     *
     * @return array<string, mixed>
     */
    private function settings(ObjectDefinitionDto $object, FieldDefinitionDto $field, ItemReferences $refs): array
    {
        $settings = $field->settings;
        foreach ($this->fieldTypes->references($field->type, $field->settings) as $reference) {
            // The owner is read from the app's settings, where "target" is still a name.
            $settings[$reference->setting] = ReferenceKind::Object === $reference->kind
                ? $refs->object($reference->id)
                : $refs->field(match ($reference->of) {
                    FieldOwner::Own, null => $object->name,
                    FieldOwner::Target => self::nameSetting($field, 'target'),
                    FieldOwner::Through => self::nameSetting($field, 'through'),
                }, $reference->id);
        }

        return $settings;
    }

    private function viewDocument(ObjectDefinitionDto $object, ViewDefinitionDto $view, string $id, ItemReferences $refs): Document
    {
        return new Document(DocumentKind::View, $id, [
            'object' => $refs->object($object->name),
            'kind' => $view->kind->value,
            'name' => $view->name,
            'default' => $view->isDefault,
            // As the app stores it: the sanitized HTML of a form view, the YAML of a grid view.
            // Both name fields by name, within their object.
            'source' => $view->source,
        ], \sprintf('views/%s.%s.%s.yaml', $object->name, $view->kind->value, $view->name));
    }

    private function formDocument(FormDefinitionDto $form, string $id, ItemReferences $refs): Document
    {
        // The definition as written (its YAML comments do not survive), objects and vias as ids.
        $definition = Yaml::parse($form->source);

        return new Document(DocumentKind::Form, $id, [
            'name' => $form->name,
            // The app compiled this source when the form was saved: it is a map.
            'definition' => self::withIds(\is_array($definition) ? $definition : [], $refs),
        ], \sprintf('forms/%s.yaml', $form->name));
    }

    /**
     * @param array<mixed> $node a node of the definition: the root, or a section
     *
     * @return array<mixed>
     */
    private static function withIds(array $node, ItemReferences $refs): array
    {
        $object = \is_string($node['object'] ?? null) ? $node['object'] : '';
        $node['object'] = $refs->object($object);
        if (\is_string($node['via'] ?? null)) {
            $node['via'] = $refs->field($object, $node['via']);
        }
        if (\is_array($node['sections'] ?? null)) {
            $node['sections'] = array_map(
                static fn (mixed $section): mixed => \is_array($section) ? self::withIds($section, $refs) : $section,
                $node['sections'],
            );
        }

        return $node;
    }

    /**
     * One document per language that has something to say about the exported items: their
     * translations, and the {t:name} texts their layouts use (in the default language too, where
     * a text has no other place).
     *
     * @param array<string, ObjectDefinitionDto> $objects
     * @param array<string, FormDefinitionDto>   $forms
     * @param list<string>                       $sections   the names of the navigation's sections
     * @param list<string>                       $dashboards the dashboards' names
     * @param array<string, BlockSource>         $blocks
     * @param BlockNames                         $names      of what the blocks open, which the keys of their items name
     *
     * @return list<Document>
     */
    private function translationDocuments(string $prefix, array $objects, array $forms, array $sections, array $dashboards, array $blocks, BlockNames $names): array
    {
        $used = [];
        foreach ($objects as $object) {
            foreach ($object->views as $view) {
                $used = [...$used, ...ViewDefinitionDto::textTokens($view->source)];
            }
        }
        foreach ($forms as $form) {
            $used = [...$used, ...ViewDefinitionDto::textTokens($form->source)];
        }
        $used = array_flip($used);

        $blockNames = array_values(array_map(static fn (BlockSource $block): string => $block->name, $blocks));
        $entries = [];
        foreach ($this->translations->texts() as $text) {
            if (isset($used[$text->name])) {
                foreach ($text->texts as $locale => $value) {
                    $entries[$locale][TranslationKey::text($text->name)] = $value;
                }
            }
        }
        $default = $this->translations->defaultLocale();
        foreach ($this->translations->locales() as $locale) {
            if ($locale === $default) {
                continue;
            }
            foreach ($this->translations->entries($locale) as $entry) {
                if (null !== $entry->translation && !$entry->isText() && self::belongsTo($entry->key, $objects, $forms, $sections, $dashboards, $blockNames)) {
                    $entries[$locale][$names->keyToId($entry->key)] = $entry->translation;
                }
            }
        }

        $documents = [];
        foreach ($this->translations->locales() as $locale) {
            if ([] === ($entries[$locale] ?? [])) {
                continue;
            }
            ksort($entries[$locale]);
            $documents[] = new Document(DocumentKind::Translations, \sprintf('%s.translations.%s', $prefix, strtolower($locale)), [
                'locale' => $locale,
                'entries' => $entries[$locale],
            ], \sprintf('translations/%s.yaml', $locale));
        }

        return $documents;
    }

    /**
     * @param array<string, ObjectDefinitionDto> $objects
     * @param array<string, FormDefinitionDto>   $forms
     * @param list<string>                       $sections
     * @param list<string>                       $dashboards
     * @param list<string>                       $blocks
     */
    private static function belongsTo(string $key, array $objects, array $forms, array $sections, array $dashboards, array $blocks): bool
    {
        $prefixes = [
            ...array_map(TranslationKey::navigation(...), $sections),
            ...array_map(static fn (string $dashboard): string => TranslationKey::dashboard($dashboard), $dashboards),
            ...array_map(static fn (string $block): string => TranslationKey::block($block), $blocks),
        ];
        foreach (array_keys($objects) as $object) {
            $prefixes = [...$prefixes, ...TranslationKey::objectPrefixes($object)];
        }
        foreach (array_keys($forms) as $form) {
            $prefixes = [...$prefixes, TranslationKey::form($form), 'section.'.$form, 'description.'.$form, 'service.'.$form];
        }
        foreach ($prefixes as $prefix) {
            if ($key === $prefix || str_starts_with($key, $prefix.'.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * A field naming a field of a required object (dependsVia, throughTarget…), a section of a
     * form joined through one: it must be a field the required package owns, one
     * added here would not be on the instance installing the export.
     *
     * @param array<string, ObjectDefinitionDto> $objects the exported objects
     * @param array<string, FormDefinitionDto>   $forms
     * @param array<string, string>              $owners  object name => the package owning it
     *
     * @throws InvalidExport
     */
    private function checkRequiredFields(array $objects, array $forms, RequiredItems $required, array $owners): void
    {
        $owned = $required->fieldIds();
        $check = static function (string $object, string $field, string $pointing, string $setting) use ($objects, $owned, $owners): void {
            if (!isset($objects[$object]) && !isset($owned[$object][$field])) {
                throw InvalidExport::notOwnedByRequirement($pointing, $setting, $object.'.'.$field, $owners[$object] ?? '?');
            }
        };
        foreach ($objects as $object) {
            foreach ($object->fields as $field) {
                foreach ($this->fieldTypes->references($field->type, $field->settings) as $reference) {
                    if (ReferenceKind::Field === $reference->kind) {
                        $check(match ($reference->of) {
                            FieldOwner::Own, null => $object->name,
                            FieldOwner::Target => self::nameSetting($field, 'target'),
                            FieldOwner::Through => self::nameSetting($field, 'through'),
                        }, $reference->id, $object->name, $field->name.'.'.$reference->setting);
                    }
                }
            }
        }
        foreach ($forms as $form) {
            $definition = Yaml::parse($form->source);
            foreach (self::vias(\is_array($definition) ? $definition : []) as [$object, $via]) {
                $check($object, $via, $object, 'via in form '.$form->name);
            }
        }
    }

    /**
     * The sections of a form's definition joined through a field: their object, the field.
     *
     * @param array<mixed> $node
     *
     * @return list<array{string, string}>
     */
    private static function vias(array $node): array
    {
        $vias = \is_string($node['object'] ?? null) && \is_string($node['via'] ?? null) ? [[$node['object'], $node['via']]] : [];
        foreach (\is_array($node['sections'] ?? null) ? $node['sections'] : [] as $section) {
            $vias = [...$vias, ...(\is_array($section) ? self::vias($section) : [])];
        }

        return $vias;
    }

    /**
     * @param list<Document>        $documents
     * @param array<string, string> $requires  the packages it requires: name => constraint
     */
    private function manifest(ExportPackageCommand $command, array $documents, array $requires): Document
    {
        $directories = array_values(array_unique(array_map(static fn (Document $document): string => $document->kind->directory(), $documents)));
        $spec = [
            'version' => $command->version,
            'label' => $command->label ?? ucfirst(str_replace('-', ' ', explode('/', $command->name)[1])),
        ];
        if (null !== $command->description) {
            $spec['description'] = $command->description;
        }

        return new Document(DocumentKind::Package, $command->name, $spec + [
            'license' => $command->license,
            'requires' => ['format' => Format::VERSION] + $requires,
            'resources' => array_map(static fn (string $directory): string => $directory.'/*.yaml', $directories),
        ], Format::MANIFEST);
    }

    private static function nameSetting(FieldDefinitionDto $field, string $key): string
    {
        $value = $field->settings[$key] ?? null;

        return \is_string($value) ? $value : throw new \LogicException(\sprintf('Field "%s" names no object in its setting "%s".', $field->name, $key));
    }
}
