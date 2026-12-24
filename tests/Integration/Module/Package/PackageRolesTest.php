<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Package;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Package\Application\Command\ExportPackageCommand;
use App\Module\Package\Application\InstallReport;
use App\Module\Package\Application\PackageExporter;
use App\Module\Package\Application\PackageInstaller;
use App\Module\Package\Application\Upgrade\PackageUpgrader;
use App\Module\Package\Application\Upgrade\Strategy;
use App\Module\Package\Domain\Exception\InstallRefused;
use App\Module\Package\Domain\Exception\InvalidExport;
use App\Module\Package\Domain\Exception\UpgradeRefused;
use App\Module\Package\Domain\Model\ItemKind;
use App\Module\Package\Domain\Repository\PackageItemRepository;
use App\Module\Workflow\Domain\Repository\WorkflowRepository;
use App\Tests\Support\ExamplePackage;
use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\Package;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Roles in a package (the example package with a manual workflow and two roles, built here):
 * created with the permissions they name by id, assigned to no one; upgraded three-way, what an
 * admin gave them that no package can say kept; a role the new version drops left to the
 * workspace; exported back.
 */
final class PackageRolesTest extends KernelTestCase
{
    private const array DISCONTINUE = [
        'trigger' => ['on' => 'manual', 'object' => 'acme.product', 'label' => 'Discontinue'],
        'steps' => [['key' => 'stop', 'type' => 'refuse', 'message' => 'Not yet.']],
    ];

    private const array VIEWER = [
        'name' => 'ROLE_SHOP_VIEWER',
        'label' => 'Shop viewer',
        'records' => [['object' => 'acme.product', 'actions' => ['read']], ['object' => 'acme.category', 'actions' => ['read']]],
    ];

    private const array CLERK = [
        'name' => 'ROLE_SHOP_CLERK',
        'label' => 'Clerk',
        'description' => 'Keeps the catalogue.',
        'records' => [['object' => 'acme.product', 'actions' => ['read', 'create', 'update']]],
        'workflows' => ['acme.workflow.discontinue'],
        'includes' => ['acme.role.viewer'],
    ];

    public function testInstallsTheRolesWithTheirPermissionsAssignedToNoOne(): void
    {
        $report = $this->install();

        self::assertSame(['ROLE_SHOP_VIEWER', 'ROLE_SHOP_CLERK'], $report->roles);
        $roles = $this->roles();
        self::assertSame('Shop viewer', $roles->roles()['ROLE_SHOP_VIEWER']);
        self::assertSame('Clerk — Keeps the catalogue.', $roles->roles()['ROLE_SHOP_CLERK']);
        self::assertSame(['record.category.read', 'record.product.read'], self::sorted($roles->permissionsOf('ROLE_SHOP_VIEWER')));
        // The workflow is a draft: its run permission is made for the role all the same.
        self::assertSame(['record.product.create', 'record.product.read', 'record.product.update', $this->runPermission()], self::sorted($roles->permissionsOf('ROLE_SHOP_CLERK')));
        self::assertSame(['ROLE_SHOP_VIEWER'], $roles->childRolesOf('ROLE_SHOP_CLERK'));
        self::assertSame([], $roles->assigneesOf('ROLE_SHOP_CLERK'));
        self::assertSame(['acme.role.clerk' => 'ROLE_SHOP_CLERK', 'acme.role.viewer' => 'ROLE_SHOP_VIEWER'], $this->ownedRoles());
    }

    public function testReadsTheRolesBackAsInstalled(): void
    {
        $this->install();

        $preview = self::getContainer()->get(PackageUpgrader::class)->preview($this->package([], '1.0.1'));

        self::assertSame([[], [], []], [$preview->changes, $preview->conflicts, $preview->refusals]);
    }

    public function testARoleNameTheWorkspaceHasRefusesTheInstall(): void
    {
        $this->roles()->createRole('ROLE_SHOP_VIEWER', null, []);

        try {
            $this->install();
            self::fail('A collision.');
        } catch (InstallRefused $e) {
            self::assertSame(['roles/viewer.yaml: spec.name: This instance already has a role "ROLE_SHOP_VIEWER".'], array_map(strval(...), $e->reasons));
        }
        self::assertFalse(self::getContainer()->get(MetadataRegistryInterface::class)->hasObject('product'));
    }

    public function testAnUpgradeKeepsWhatAnAdminGaveThatNoPackageCanSay(): void
    {
        $this->install();
        self::getContainer()->get(PermissionSynchronizer::class)->syncAll();
        $roles = $this->roles();
        $roles->setPermissions('ROLE_SHOP_VIEWER', [...$roles->permissionsOf('ROLE_SHOP_VIEWER'), Permissions::MEMBERS]);
        $roles->createRole('ROLE_AUDITOR', null, []);
        $roles->setChildRoles('ROLE_SHOP_VIEWER', ['ROLE_AUDITOR']);
        self::getContainer()->get(RbacManagerInterface::class)->assign('ada@example.com', 'ROLE_SHOP_VIEWER');

        $this->upgrade($this->package(['roles/viewer.yaml' => static fn (array $spec): array => ['label' => 'Viewer', 'records' => [...self::VIEWER['records'], ['object' => 'acme.tag', 'actions' => ['read']]]] + $spec], '1.1.0'));

        self::assertSame('Viewer', $roles->roles()['ROLE_SHOP_VIEWER']);
        self::assertSame([Permissions::MEMBERS, 'record.category.read', 'record.product.read', 'record.tag.read'], self::sorted($roles->permissionsOf('ROLE_SHOP_VIEWER')));
        self::assertSame(['ROLE_AUDITOR'], $roles->childRolesOf('ROLE_SHOP_VIEWER'));
        self::assertSame(['ada@example.com'], $roles->assigneesOf('ROLE_SHOP_VIEWER'));
    }

    public function testRightsBothChangedAreAConflict(): void
    {
        $this->install();
        $roles = $this->roles();
        $roles->setPermissions('ROLE_SHOP_VIEWER', [...$roles->permissionsOf('ROLE_SHOP_VIEWER'), 'record.tag.read']);
        $changed = $this->package(['roles/viewer.yaml' => static fn (array $spec): array => ['records' => [['object' => 'acme.product', 'actions' => ['read']]]] + $spec], '1.1.0');

        try {
            $this->upgrade($changed);
            self::fail('A conflict.');
        } catch (UpgradeRefused $e) {
            self::assertSame(['roles/viewer.yaml: change role acme.role.viewer, changed here too'], array_map(strval(...), $e->reasons));
        }
        $this->upgrade($changed, Strategy::Overwrite);

        self::assertSame(['record.product.read'], $roles->permissionsOf('ROLE_SHOP_VIEWER'));
    }

    public function testARenamedRoleKeepsItsMembersAndItsPlace(): void
    {
        $this->install();
        self::getContainer()->get(RbacManagerInterface::class)->assign('ada@example.com', 'ROLE_SHOP_VIEWER');

        $this->assertUpgradeRefused($this->package(['roles/viewer.yaml' => self::renamed(...)], '1.1.0'), 'roles/viewer.yaml: role acme.role.viewer: a rename needs a new major version, 1.1.0 is not one.');
        $this->upgrade($this->package(['roles/viewer.yaml' => self::renamed(...)], '2.0.0'));

        $roles = $this->roles();
        self::assertArrayNotHasKey('ROLE_SHOP_VIEWER', $roles->roles());
        self::assertSame(['ada@example.com'], $roles->assigneesOf('ROLE_SHOP_READER'));
        self::assertSame(['ROLE_SHOP_READER'], $roles->childRolesOf('ROLE_SHOP_CLERK'));
        self::assertSame('ROLE_SHOP_READER', $this->ownedRoles()['acme.role.viewer']);
    }

    public function testARoleTheNewVersionDropsStaysTheWorkspaces(): void
    {
        $this->install();
        self::getContainer()->get(RbacManagerInterface::class)->assign('ada@example.com', 'ROLE_SHOP_VIEWER');

        $this->upgrade($this->package([
            'roles/viewer.yaml' => null,
            'roles/clerk.yaml' => static fn (array $spec): array => array_diff_key($spec, ['includes' => true]),
        ], '2.0.0'));

        $roles = $this->roles();
        self::assertSame(['record.category.read', 'record.product.read'], self::sorted($roles->permissionsOf('ROLE_SHOP_VIEWER')));
        self::assertSame(['ada@example.com'], $roles->assigneesOf('ROLE_SHOP_VIEWER'));
        self::assertSame([], $roles->childRolesOf('ROLE_SHOP_CLERK'));
        self::assertSame(['acme.role.clerk' => 'ROLE_SHOP_CLERK'], $this->ownedRoles());
    }

    public function testARoleAnAdminDeletedStaysDeletedUntilAVersionChangingItIsTaken(): void
    {
        $this->install();
        $roles = $this->roles();
        $roles->deleteRole('ROLE_SHOP_VIEWER');

        $this->upgrade($this->package([], '1.0.1'));
        self::assertArrayNotHasKey('ROLE_SHOP_VIEWER', $roles->roles());
        self::assertSame([], $roles->childRolesOf('ROLE_SHOP_CLERK'));

        // Still so after another version leaving the role as it was.
        $this->upgrade($this->package([], '1.1.0'));
        self::assertArrayNotHasKey('ROLE_SHOP_VIEWER', $roles->roles());

        $changed = $this->package(['roles/viewer.yaml' => static fn (array $spec): array => ['label' => 'Shop reader'] + $spec], '1.2.0');
        $this->assertUpgradeRefused($changed, 'roles/viewer.yaml: change role acme.role.viewer, changed here too');
        $this->upgrade($changed, Strategy::Overwrite);
        self::assertSame('Shop reader', $roles->roles()['ROLE_SHOP_VIEWER']);
        self::assertSame('ROLE_SHOP_VIEWER', $this->ownedRoles()['acme.role.viewer']);
    }

    public function testANewRoleNamedAsALocalOneRefusesTheUpgrade(): void
    {
        $this->install();
        $this->roles()->createRole('ROLE_SHOP_MANAGER', null, []);
        $manager = new Document(DocumentKind::Role, 'acme.role.manager', ['name' => 'ROLE_SHOP_MANAGER', 'label' => 'Manager', 'includes' => ['acme.role.clerk']], 'roles/manager.yaml');
        $package = $this->package([], '1.1.0');

        $this->assertUpgradeRefused(new Package($package->manifest, [...$package->documents, $manager], $package->directory), 'roles/manager.yaml: role acme.role.manager: this instance already has a role "ROLE_SHOP_MANAGER".');
    }

    public function testExportsTheRolesWithTheirIds(): void
    {
        $this->install();

        $package = $this->exporter()->export(new ExportPackageCommand('acme/shop', '1.1.0', ['category', 'product', 'tag'], ['catalogue'], workflows: ['Discontinue'], roles: ['ROLE_SHOP_CLERK', 'ROLE_SHOP_VIEWER']));

        $roles = $package->documentsOf(DocumentKind::Role);
        self::assertSame(['acme.role.clerk', 'acme.role.viewer'], array_map(static fn (Document $document): string => $document->id, $roles));
        self::assertSame('roles/shop_clerk.yaml', $roles[0]->path);
        self::assertSame([
            'name' => 'ROLE_SHOP_CLERK',
            'label' => 'Clerk',
            'description' => 'Keeps the catalogue.',
            'records' => [['object' => 'acme.product', 'actions' => ['read', 'create', 'update']]],
            'workflows' => ['acme.workflow.discontinue'],
            'includes' => ['acme.role.viewer'],
        ], $roles[0]->spec);
    }

    /**
     * The package format has no sharing: a role's share permission neither fails the export nor
     * reaches the package.
     */
    public function testAnExportLeavesTheSharePermissionsOut(): void
    {
        $this->install();
        self::getContainer()->get(PermissionSynchronizer::class)->syncAll();
        $roles = $this->roles();
        $roles->setPermissions('ROLE_SHOP_CLERK', [...$roles->permissionsOf('ROLE_SHOP_CLERK'), 'record.product.share']);

        $package = $this->exporter()->export(new ExportPackageCommand('acme/shop', '1.1.0', ['category', 'product', 'tag'], ['catalogue'], workflows: ['Discontinue'], roles: ['ROLE_SHOP_CLERK', 'ROLE_SHOP_VIEWER']));

        self::assertSame([['object' => 'acme.product', 'actions' => ['read', 'create', 'update']]], $package->documentsOf(DocumentKind::Role)[0]->spec['records'] ?? null);
    }

    public function testAnExportRefusesARightItCantCarry(): void
    {
        $this->install();
        self::getContainer()->get(PermissionSynchronizer::class)->syncAll();
        $roles = $this->roles();

        self::assertSame('There is no role "ROLE_NOBODY".', $this->exportError([], ['ROLE_NOBODY']));
        self::assertSame('Role "ROLE_SHOP_VIEWER" belongs to the installed package acme/shop: export it with that one. A package requiring acme/shop can include it.', $this->exportError([], ['ROLE_SHOP_VIEWER']));
        $roles->createRole('ROLE_MANAGER', null, [Permissions::MEMBERS]);
        self::assertSame('Role "ROLE_MANAGER" gives permission "admin.members", which a package exporting these items can\'t give: add it to the export, or take it from the role first.', $this->exportError([], ['ROLE_MANAGER']));
        // Rights on the installed package's items, and its role: the export requires it.
        $roles->createRole('ROLE_BUYER', 'Buyer', ['record.product.read', $this->runPermission()]);
        $roles->setChildRoles('ROLE_BUYER', ['ROLE_SHOP_VIEWER']);
        $manifest = $this->exporter()->export(new ExportPackageCommand('acme/other', '1.0.0', [], roles: ['ROLE_BUYER']))->manifest;
        self::assertSame('^1.0', \is_array($manifest->spec['requires'] ?? null) ? $manifest->spec['requires']['acme/shop'] ?? null : null);
    }

    public function testARoleNamesTheItemsOfAPackageItRequires(): void
    {
        $installer = self::getContainer()->get(PackageInstaller::class);
        $installer->install(self::withRole(ExamplePackage::places(), new Document(DocumentKind::Role, 'acme.role.geography', ['name' => 'ROLE_GEOGRAPHY', 'label' => 'Geography', 'records' => [['object' => 'acme.region', 'actions' => ['read']]]], 'roles/geography.yaml')), ExamplePackage::PLACES);
        $registrar = new Document(DocumentKind::Role, 'acme.role.registrar', [
            'name' => 'ROLE_REGISTRAR',
            'label' => 'Registrar',
            'records' => [['object' => 'acme.person', 'actions' => ['read', 'create']], ['object' => 'acme.region', 'actions' => ['read']]],
            'includes' => ['acme.role.geography'],
        ], 'roles/registrar.yaml');
        $installer->install(self::withRole(ExamplePackage::people(), $registrar), ExamplePackage::PEOPLE);

        $roles = $this->roles();
        self::assertSame(['record.person.create', 'record.person.read', 'record.region.read'], self::sorted($roles->permissionsOf('ROLE_REGISTRAR')));
        self::assertSame(['ROLE_GEOGRAPHY'], $roles->childRolesOf('ROLE_REGISTRAR'));
        // Read back by the ids of the required package's items: nothing to upgrade.
        $owned = $this->exporter()->ownedState('acme/people')->documentsOf(DocumentKind::Role);
        self::assertSame([['object' => 'acme.person', 'actions' => ['read', 'create']], ['object' => 'acme.region', 'actions' => ['read']]], $owned[0]->spec['records'] ?? null);
        self::assertSame(['acme.role.geography'], $owned[0]->spec['includes'] ?? null);
    }

    /**
     * The example package with its manual workflow and two roles, some documents changed (a
     * closure) or removed (null); its seeds left out of a new version.
     *
     * @param array<string, (\Closure(array<string, mixed>): array<string, mixed>)|null> $changes
     */
    private function package(array $changes = [], ?string $version = null): Package
    {
        $fixture = ExamplePackage::package();
        $documents = [
            ...array_filter($fixture->documents, static fn (Document $document): bool => null === $version || DocumentKind::Seed !== $document->kind),
            new Document(DocumentKind::Workflow, 'acme.workflow.discontinue', ['name' => 'Discontinue', 'definition' => self::DISCONTINUE], 'workflows/discontinue.yaml'),
            new Document(DocumentKind::Role, 'acme.role.viewer', self::VIEWER, 'roles/viewer.yaml'),
            new Document(DocumentKind::Role, 'acme.role.clerk', self::CLERK, 'roles/clerk.yaml'),
        ];
        $changed = [];
        foreach ($documents as $document) {
            if (\array_key_exists($document->path, $changes) && null === $changes[$document->path]) {
                continue;
            }
            $change = $changes[$document->path] ?? null;
            $changed[] = null === $change ? $document : new Document($document->kind, $document->id, $change($document->spec), $document->path);
        }
        $spec = $fixture->manifest->spec;
        $spec['resources'] = [...(\is_array($spec['resources'] ?? null) ? $spec['resources'] : []), 'workflows/*.yaml', 'roles/*.yaml'];
        if (null !== $version) {
            $spec['version'] = $version;
        }

        return new Package(new Document($fixture->manifest->kind, $fixture->manifest->id, $spec, $fixture->manifest->path), $changed, $fixture->directory);
    }

    /**
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    private static function renamed(array $spec): array
    {
        return ['name' => 'ROLE_SHOP_READER'] + $spec;
    }

    /**
     * Why an export is refused; '' when it isn't.
     *
     * @param list<string> $objects
     * @param list<string> $roles
     */
    private function exportError(array $objects, array $roles): string
    {
        try {
            $this->exporter()->export(new ExportPackageCommand('acme/other', '1.0.0', $objects, roles: $roles));
        } catch (InvalidExport $e) {
            return $e->getMessage();
        }

        return '';
    }

    private static function withRole(Package $package, Document $role): Package
    {
        $spec = $package->manifest->spec;
        $spec['resources'] = [...(\is_array($spec['resources'] ?? null) ? $spec['resources'] : []), 'roles/*.yaml'];

        return new Package(new Document($package->manifest->kind, $package->manifest->id, $spec, $package->manifest->path), [...$package->documents, $role], $package->directory);
    }

    private function install(): InstallReport
    {
        return self::getContainer()->get(PackageInstaller::class)->install($this->package(), ExamplePackage::DIRECTORY);
    }

    private function upgrade(Package $package, ?Strategy $strategy = null): void
    {
        self::getContainer()->get(PackageUpgrader::class)->upgrade($package, ExamplePackage::DIRECTORY, $strategy);
    }

    private function assertUpgradeRefused(Package $package, string $reason): void
    {
        try {
            $this->upgrade($package);
            self::fail(\sprintf('Refused: %s', $reason));
        } catch (UpgradeRefused $e) {
            self::assertContains($reason, array_map(strval(...), $e->reasons), implode("\n", array_map(strval(...), $e->reasons)));
        }
    }

    private function roles(): WorkspaceRolesInterface
    {
        return self::getContainer()->get(WorkspaceRolesInterface::class);
    }

    private function exporter(): PackageExporter
    {
        return self::getContainer()->get(PackageExporter::class);
    }

    /**
     * The run permission of the package's workflow, which names its id in the app.
     */
    private function runPermission(): string
    {
        $workflow = self::getContainer()->get(WorkflowRepository::class)->findByName('Discontinue') ?? self::fail('No workflow "Discontinue".');

        return Permissions::workflowRun($workflow->getId()->toRfc4122());
    }

    /**
     * @return array<string, string> role id => the name recorded
     */
    private function ownedRoles(): array
    {
        $owned = [];
        foreach (self::getContainer()->get(PackageItemRepository::class)->itemsOf('acme/shop') as $item) {
            if (ItemKind::Role === $item->getKind()) {
                $owned[$item->getItemId()] = $item->getLocalId();
            }
        }
        ksort($owned);

        return $owned;
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
