<?php

declare(strict_types=1);

namespace App\Module\Package\Domain\Exception;

use App\Module\Package\Contract\Exception\PackageException;

final class InvalidExport extends PackageException
{
    public static function invalidName(string $name): self
    {
        return new self(\sprintf('"%s" is not a package name: vendor/name, lowercase letters, digits and hyphens (e.g. acme/shop).', $name));
    }

    public static function invalidVersion(string $version): self
    {
        return new self(\sprintf('"%s" is not a version: major.minor.patch, e.g. 1.0.0.', $version));
    }

    public static function nothingToExport(): self
    {
        return new self('Nothing to export: name at least one object, form, workflow, role, section, dashboard or block.');
    }

    public static function noSection(string $section): self
    {
        return new self(\sprintf('The navigation has no section "%s".', $section));
    }

    public static function sectionOwnedByAnother(string $section, string $package): self
    {
        return new self(\sprintf('Section "%s" belongs to the installed package %s: export it with that one.', $section, $package));
    }

    public static function emptySection(string $section): self
    {
        return new self(\sprintf('Section "%s" lists nothing: a package\'s section lists at least one object, form, grid view or dashboard.', $section));
    }

    public static function sectionOutsideTheExport(string $section, string $what): self
    {
        return new self(\sprintf('Section "%s" lists %s, which is not exported: add it to the export, or take it out of the section first.', $section, $what));
    }

    public static function noDashboard(string $dashboard): self
    {
        return new self(\sprintf('There is no dashboard "%s".', $dashboard));
    }

    public static function dashboardOwnedByAnother(string $dashboard, string $package): self
    {
        return new self(\sprintf('Dashboard "%s" belongs to the installed package %s: export it with that one.', $dashboard, $package));
    }

    public static function dashboardOutsideTheExport(string $dashboard, string $what): self
    {
        return new self(\sprintf('Dashboard "%s" names %s, which is not exported: add it to the export, or take it out of the dashboard first.', $dashboard, $what));
    }

    public static function noBlock(string $block): self
    {
        return new self(\sprintf('There is no block "%s".', $block));
    }

    public static function blockOwnedByAnother(string $block, string $package): self
    {
        return new self(\sprintf('Block "%s" belongs to the installed package %s: export it with that one.', $block, $package));
    }

    public static function blockOutsideTheExport(string $block, string $what): self
    {
        return new self(\sprintf('Block "%s" names %s, which is not exported: add it to the export, or take it out of the block first.', $block, $what));
    }

    public static function blockNotExported(string $where, string $block): self
    {
        return new self(\sprintf('%s places block "%s", which is not exported: add it to the export, or remove its token first.', $where, $block));
    }

    public static function noRole(string $role): self
    {
        return new self(\sprintf('There is no role "%s".', $role));
    }

    public static function roleOwnedByAnother(string $role, string $package): self
    {
        return new self(\sprintf('Role "%s" belongs to the installed package %s: export it with that one. A package requiring %s can include it.', $role, $package, $package));
    }

    public static function roleOutsideTheExport(string $role, string $what): self
    {
        return new self(\sprintf('Role "%s" gives %s, which a package exporting these items can\'t give: add it to the export, or take it from the role first.', $role, $what));
    }

    public static function noWorkflow(string $workflow): self
    {
        return new self(\sprintf('There is no workflow "%s".', $workflow));
    }

    public static function workflowOwnedByAnother(string $workflow, string $package): self
    {
        return new self(\sprintf('Workflow "%s" belongs to the installed package %s: export it with that one. A package requiring %s can call it.', $workflow, $package, $package));
    }

    public static function workflowOutsideTheExport(string $workflow, string $what): self
    {
        return new self(\sprintf('Workflow "%s" names %s, which is not exported: add it to the export.', $workflow, $what));
    }

    public static function brokenWorkflow(string $workflow, string $why): self
    {
        return new self(\sprintf('Workflow "%s" cannot be read: %s Fix its draft first.', $workflow, $why));
    }

    public static function outsideTheExport(string $object, string $setting, string $target): self
    {
        return new self(\sprintf('Object "%s" points at "%s" (%s), which is not exported: add it to the objects.', $object, $target, $setting));
    }

    public static function ownedByAnother(string $object, string $package): self
    {
        return new self(\sprintf('Object "%s" belongs to the installed package %s: export it with that one. A package requiring %s can point at it.', $object, $package, $package));
    }

    public static function notOwnedByRequirement(string $object, string $setting, string $target, string $package): self
    {
        return new self(\sprintf('Object "%s" points at "%s" (%s), which was added here to an object of %s: a package can point only at what the packages it requires own.', $object, $target, $setting, $package));
    }

    public static function unseededRecord(string $object, string $field, string $target, string $id): self
    {
        return new self(\sprintf('The records of "%s" point at record %s of "%s" (%s), which the package owning "%s" does not seed: an instance installing the export would not have it.', $object, $id, $target, $field, $target));
    }

    public static function formOutsideTheExport(string $form, string $object): self
    {
        return new self(\sprintf('Form "%s" writes object "%s", which is not exported: add it to the objects.', $form, $object));
    }

    public static function seedOfNoObject(string $object): self
    {
        return new self(\sprintf('A seed of "%s" needs the object itself: add it to the objects.', $object));
    }

    public static function seedAndSample(string $object): self
    {
        return new self(\sprintf('The records of "%s" are exported as a seed or as samples: one of the two.', $object));
    }

    public static function pointsAtSample(string $object, string $field, string $target, string $id): self
    {
        return new self(\sprintf('The records of "%s" point at record %s of "%s" (%s), a sample record of its package, which is left out: export the records of both as samples, or change the reference.', $object, $id, $target, $field));
    }

    public static function noKey(string $object, string $why): self
    {
        return new self(\sprintf('The records of "%s" need a key, a unique field naming each record: %s.', $object, $why));
    }

    public static function recordWithoutKey(string $object, string $key, string $id): self
    {
        return new self(\sprintf('Record %s of "%s" has no %s: every exported record needs its key.', $id, $object, $key));
    }

    public static function seedOutsideTheExport(string $object, string $field, string $target): self
    {
        return new self(\sprintf('The records of "%s" point at records of "%s" (%s): export its records too.', $object, $target, $field));
    }

    public static function keyWithSeparator(string $object, string $key): self
    {
        return new self(\sprintf('The key "%s" of a record of "%s" holds "|", which separates the keys of a many-to-many field.', $key, $object));
    }

    public static function labelWithSeparator(string $object, string $field, string $label): self
    {
        return new self(\sprintf('A record of "%s" holds the label "%s" in "%s": "|" separates the labels in a seed, so it cannot be exported.', $object, $label, $field));
    }

    /**
     * @param list<string> $problems
     */
    public static function brokenPackage(array $problems): self
    {
        // Every item comes from the app, already checked: this is a bug in the export.
        return new self(\sprintf('The export does not follow the package format: %s', implode('; ', $problems)));
    }
}
