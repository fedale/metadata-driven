<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Package;

use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Dashboard\Contract\WorkspaceDashboardsInterface;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemDto;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Metadata\Contract\MetadataTranslationsInterface;
use App\Module\Metadata\Contract\WorkspaceNavigationInterface;
use App\Module\Package\Application\Command\ExportPackageCommand;
use App\Module\Package\Application\InstallReport;
use App\Module\Package\Application\PackageExporter;
use App\Module\Package\Application\PackageInstaller;
use App\Module\Package\Application\Upgrade\PackageUpgrader;
use App\Module\Package\Domain\Exception\InstallRefused;
use App\Module\Package\Domain\Exception\InvalidExport;
use App\Module\Package\Domain\Exception\UpgradeRefused;
use App\Module\Package\Domain\Model\ItemKind;
use App\Module\Package\Domain\Repository\PackageItemRepository;
use App\Tests\Support\ExamplePackage;
use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\Package;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Dashboards in a package (the example package with a role, two dashboards, the section listing
 * one and their translations, built here): created at install with the objects and the roles they
 * name by id, upgraded three-way, exported back.
 */
final class PackageDashboardsTest extends KernelTestCase
{
    private const array OVERVIEW = [
        'label' => 'The shop at a glance',
        'roles' => ['acme.role.viewer'],
        'refresh' => 15,
        'filters' => [['name' => 'category', 'type' => 'record', 'label' => 'Category', 'object' => 'acme.category', 'fields' => ['acme.product' => 'category']]],
        'tiles' => [
            ['type' => 'number', 'label' => 'Products', 'object' => 'acme.product'],
            ['type' => 'table', 'label' => 'By category', 'object' => 'acme.product', 'group_by' => 'category', 'values' => ['count', 'sum.seats']],
        ],
    ];

    private const array TAGS = ['label' => 'Tags', 'tiles' => [['type' => 'number', 'label' => 'Tags', 'object' => 'acme.tag']]];

    private const array DASHBOARDS = ['overview' => self::OVERVIEW, 'tags' => self::TAGS];

    private const array ITALIAN = ['dashboard.overview.label' => 'Il negozio in breve', 'dashboard.overview.tile.products' => 'Prodotti', 'dashboard.overview.filter.category' => 'Categoria'];

    public function testInstallsTheDashboardsWithTheNamesOfTheInstance(): void
    {
        $report = $this->install();

        self::assertSame(['overview', 'tags'], $report->dashboards);
        self::assertSame([
            'label' => 'The shop at a glance',
            'roles' => ['ROLE_SHOP_VIEWER'],
            'refresh' => 15,
            'filters' => [['name' => 'category', 'type' => 'record', 'label' => 'Category', 'object' => 'category', 'fields' => ['product' => 'category']]],
            'tiles' => [
                ['type' => 'number', 'label' => 'Products', 'object' => 'product'],
                ['type' => 'table', 'label' => 'By category', 'object' => 'product', 'group_by' => 'category', 'values' => ['count', 'sum.seats']],
            ],
        ], $this->definitions()['overview']);
        self::assertSame(['object:'.$this->objectId('product'), 'dashboard:'.$this->id('overview')], $this->sectionItems());
        self::assertEquals(self::ITALIAN, array_intersect_key($this->italian(), self::ITALIAN));
    }

    public function testReadsTheDashboardsBackAsInstalled(): void
    {
        $this->install();

        $preview = self::getContainer()->get(PackageUpgrader::class)->preview($this->package(version: '1.0.1'));
        self::assertSame([[], [], []], [$preview->changes, $preview->conflicts, $preview->refusals]);
    }

    public function testANameTheWorkspaceHasRefusesTheInstall(): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->createObject('supplier', 'Supplier', 'Suppliers');
        $this->dashboards()->create('tags', ['label' => 'Mine', 'tiles' => [['type' => 'number', 'label' => 'All', 'object' => 'supplier']]]);

        try {
            $this->install();
            self::fail('A collision.');
        } catch (InstallRefused $e) {
            self::assertSame(['dashboards/tags.yaml: spec.name: This instance already has a dashboard "tags".'], array_map(strval(...), $e->reasons));
        }
        self::assertFalse(self::getContainer()->get(MetadataRegistryInterface::class)->hasObject('product'));
    }

    public function testADefinitionTheAppRefusesInstallsNothing(): void
    {
        try {
            $this->install($this->package(['tags' => ['label' => 'Tags', 'tiles' => [['type' => 'number', 'label' => 'Tags', 'object' => 'acme.tag', 'value' => 'sum.size']]]], []));
            self::fail('No such field.');
        } catch (InstallRefused $e) {
            self::assertCount(1, $e->reasons);
            self::assertStringStartsWith('dashboards/tags.yaml: spec.definition: ', (string) $e->reasons[0]);
        }
        self::assertFalse(self::getContainer()->get(MetadataRegistryInterface::class)->hasObject('product'));
    }

    public function testAnUpgradeChangesRenamesAddsAndRemoves(): void
    {
        $this->install();
        $overview = $this->id('overview');
        // The admin's names stay theirs.
        self::getContainer()->get(MetadataManagerInterface::class)->renameObject('product', 'item');

        $changed = self::OVERVIEW;
        $changed['tiles'][1]['label'] = 'Seats by category';
        $changed['tiles'][] = ['type' => 'number', 'label' => 'Categories', 'object' => 'acme.category'];
        $italian = ['dashboard.shop.label' => 'Il negozio in breve', 'dashboard.shop.tile.products' => 'Articoli', 'dashboard.shop.tile.categories' => 'Categorie'];
        $this->upgrade($this->package(['shop' => $changed, 'kinds' => self::TAGS], $italian, '2.0.0', ['shop' => 'overview'], 'shop'));

        self::assertSame(['kinds', 'shop'], $this->sortedNames());
        self::assertSame($overview, $this->id('shop'), 'Renamed, still the same dashboard: the section lists it.');
        self::assertSame(['object:'.$this->objectId('item'), 'dashboard:'.$overview], $this->sectionItems());
        $tiles = $this->definitions()['shop']['tiles'] ?? null;
        self::assertIsArray($tiles);
        self::assertSame(['item', 'item', 'category'], array_column($tiles, 'object'));
        self::assertEquals($italian, array_filter($this->italian(), static fn (string $key): bool => str_starts_with($key, 'dashboard.'), \ARRAY_FILTER_USE_KEY));
        self::assertSame(['acme.dashboard.kinds', 'acme.dashboard.overview'], $this->ownedDashboards());

        $this->upgrade($this->package([], [], '3.0.0', section: null));
        self::assertSame([], $this->definitions());
        self::assertSame([], $this->ownedDashboards());
    }

    public function testADashboardChangedHereIsKeptAndAConflictWhenBothDid(): void
    {
        $this->install();
        $mine = $this->definitions()['tags'];
        $mine['label'] = 'Our tags';
        $this->dashboards()->save($this->id('tags'), 'tags', $mine);

        $this->upgrade($this->package(version: '1.0.1'));
        self::assertSame($mine, $this->definitions()['tags']);

        $this->expectException(UpgradeRefused::class);
        $this->expectExceptionMessage('dashboards/tags.yaml: change dashboard acme.dashboard.tags, changed here too');
        $this->upgrade($this->package(['tags' => ['label' => 'Every tag'] + self::TAGS] + self::DASHBOARDS, version: '1.0.2'));
    }

    public function testANewDashboardNamedAsALocalOneRefusesTheUpgrade(): void
    {
        $this->install();
        $this->dashboards()->create('stock', ['label' => 'Mine', 'tiles' => [['type' => 'number', 'label' => 'All', 'object' => 'product']]]);

        $this->expectException(UpgradeRefused::class);
        $this->expectExceptionMessage('this instance already has a dashboard "stock".');
        $this->upgrade($this->package(self::DASHBOARDS + ['stock' => self::TAGS], version: '1.1.0'));
    }

    public function testExportsTheDashboardsWithTheirIds(): void
    {
        $this->install();

        $package = $this->exporter()->export(new ExportPackageCommand('acme/shop', '1.1.0', ['category', 'product', 'tag'], ['catalogue'], roles: ['ROLE_SHOP_VIEWER'], sections: ['shop'], dashboards: ['overview', 'tags']));

        $documents = [];
        foreach ($package->documentsOf(DocumentKind::Dashboard) as $dashboard) {
            $documents[$dashboard->path] = [$dashboard->id, $dashboard->spec['definition'] ?? null];
        }
        self::assertEquals(['dashboards/overview.yaml' => ['acme.dashboard.overview', self::OVERVIEW], 'dashboards/tags.yaml' => ['acme.dashboard.tags', self::TAGS]], $documents);
        $sections = $package->documentsOf(DocumentKind::Navigation)[0]->spec['sections'] ?? null;
        self::assertIsArray($sections);
        self::assertSame([['object' => 'acme.product'], ['dashboard' => 'acme.dashboard.overview']], array_column($sections, 'items')[0] ?? null);
        $entries = $package->documentsOf(DocumentKind::Translations);
        $italian = array_find($entries, static fn (Document $document): bool => 'it' === $document->spec['locale']);
        self::assertIsArray($italian?->spec['entries'] ?? null);
        self::assertSame('Prodotti', $italian->spec['entries']['dashboard.overview.tile.products'] ?? null);
    }

    public function testAnExportRefusesADashboardItCantCarry(): void
    {
        $this->install();
        self::getContainer()->get(MetadataManagerInterface::class)->createObject('supplier', 'Supplier', 'Suppliers');
        self::getContainer()->get(WorkspaceRolesInterface::class)->createRole('ROLE_BUYER', null, []);
        $this->dashboards()->create('buying', ['label' => 'Buying', 'roles' => ['ROLE_BUYER'], 'tiles' => [['type' => 'number', 'label' => 'Suppliers', 'object' => 'supplier'], ['type' => 'number', 'label' => 'Products', 'object' => 'product']]]);

        self::assertSame('There is no dashboard "reports".', $this->exportError([], ['reports']));
        self::assertSame('Dashboard "tags" belongs to the installed package acme/shop: export it with that one.', $this->exportError([], ['tags']));
        self::assertSame('Dashboard "buying" names object "supplier", which is not exported: add it to the export, or take it out of the dashboard first.', $this->exportError([], ['buying']));
        self::assertSame('Dashboard "buying" names role "ROLE_BUYER", which is not exported: add it to the export, or take it out of the dashboard first.', $this->exportError(['supplier'], ['buying']));
        // The installed package's object: the export requires it.
        $manifest = $this->exporter()->export(new ExportPackageCommand('acme/other', '1.0.0', ['supplier'], roles: ['ROLE_BUYER'], dashboards: ['buying']))->manifest;
        self::assertSame('^1.0', \is_array($manifest->spec['requires'] ?? null) ? $manifest->spec['requires']['acme/shop'] ?? null : null);
    }

    /**
     * The example package with a role, the dashboards given, a section listing the products and
     * one of them, and their Italian texts.
     *
     * @param array<string, array<string, mixed>> $dashboards definitions by name
     * @param array<string, string>               $italian
     * @param array<string, string>               $ids        the last part of a dashboard's id, when not its name
     */
    private function package(array $dashboards = self::DASHBOARDS, array $italian = self::ITALIAN, ?string $version = null, array $ids = [], ?string $section = 'overview'): Package
    {
        $fixture = ExamplePackage::package();
        $documents = [];
        foreach ($fixture->documents as $document) {
            if (null !== $version && DocumentKind::Seed === $document->kind) {
                continue;
            }
            if (DocumentKind::Translations === $document->kind && 'it' === $document->spec['locale']) {
                $spec = $document->spec;
                $spec['entries'] = [...(\is_array($spec['entries'] ?? null) ? $spec['entries'] : []), ...$italian];
                $document = new Document($document->kind, $document->id, $spec, $document->path);
            }
            $documents[] = $document;
        }
        $documents[] = new Document(DocumentKind::Role, 'acme.role.viewer', ['name' => 'ROLE_SHOP_VIEWER', 'label' => 'Shop viewer', 'records' => [['object' => 'acme.product', 'actions' => ['read']]]], 'roles/viewer.yaml');
        foreach ($dashboards as $name => $definition) {
            $documents[] = new Document(DocumentKind::Dashboard, 'acme.dashboard.'.($ids[$name] ?? $name), ['name' => $name, 'definition' => $definition], \sprintf('dashboards/%s.yaml', $name));
        }
        if (null !== $section) {
            $items = [['object' => 'acme.product']];
            if (isset($dashboards[$section])) {
                $items[] = ['dashboard' => 'acme.dashboard.'.($ids[$section] ?? $section)];
            }
            $documents[] = new Document(DocumentKind::Navigation, 'acme.navigation', ['sections' => [['id' => 'acme.navigation.shop', 'name' => 'shop', 'label' => 'Shop', 'items' => $items]]], 'navigation/shop.yaml');
        }
        $spec = $fixture->manifest->spec;
        $spec['resources'] = [...(\is_array($spec['resources'] ?? null) ? $spec['resources'] : []), 'dashboards/*.yaml', 'navigation/*.yaml', 'roles/*.yaml'];
        if (null !== $version) {
            $spec['version'] = $version;
        }

        return new Package(new Document($fixture->manifest->kind, $fixture->manifest->id, $spec, $fixture->manifest->path), $documents, $fixture->directory);
    }

    private function install(?Package $package = null): InstallReport
    {
        return self::getContainer()->get(PackageInstaller::class)->install($package ?? $this->package(), ExamplePackage::DIRECTORY);
    }

    private function upgrade(Package $package): void
    {
        self::getContainer()->get(PackageUpgrader::class)->upgrade($package, ExamplePackage::DIRECTORY);
    }

    /**
     * Why an export is refused; '' when it isn't.
     *
     * @param list<string> $objects
     * @param list<string> $dashboards
     */
    private function exportError(array $objects, array $dashboards): string
    {
        try {
            $this->exporter()->export(new ExportPackageCommand('acme/other', '1.0.0', $objects, dashboards: $dashboards));
        } catch (InvalidExport $e) {
            return $e->getMessage();
        }

        return '';
    }

    /**
     * @return array<string, array<string, mixed>> the workspace's dashboards, by name
     */
    private function definitions(): array
    {
        $definitions = [];
        foreach ($this->dashboards()->all() as $dashboard) {
            $definitions[$dashboard->name] = $dashboard->definition;
        }

        return $definitions;
    }

    /**
     * @return list<string>
     */
    private function sortedNames(): array
    {
        $names = array_keys($this->definitions());
        sort($names);

        return $names;
    }

    private function id(string $name): string
    {
        foreach ($this->dashboards()->all() as $dashboard) {
            if ($name === $dashboard->name) {
                return $dashboard->id;
            }
        }
        self::fail(\sprintf('No dashboard "%s".', $name));
    }

    private function objectId(string $name): string
    {
        return self::getContainer()->get(MetadataRegistryInterface::class)->getObject($name)->id;
    }

    /**
     * @return list<string> the first section's items, as "<kind>:<id>"
     */
    private function sectionItems(): array
    {
        $section = self::getContainer()->get(WorkspaceNavigationInterface::class)->sections()[0] ?? null;

        return null === $section ? [] : array_map(static fn (NavigationItemDto $item): string => $item->kind->value.':'.$item->targetId, $section->items);
    }

    /**
     * @return array<string, string>
     */
    private function italian(): array
    {
        $texts = [];
        foreach (self::getContainer()->get(MetadataTranslationsInterface::class)->entries('it') as $entry) {
            if (null !== $entry->translation) {
                $texts[$entry->key] = $entry->translation;
            }
        }

        return $texts;
    }

    /**
     * @return list<string> the ids of the package's dashboards
     */
    private function ownedDashboards(): array
    {
        $ids = [];
        foreach (self::getContainer()->get(PackageItemRepository::class)->itemsOf('acme/shop') as $item) {
            if (ItemKind::Dashboard === $item->getKind()) {
                $ids[] = $item->getItemId();
            }
        }
        sort($ids);

        return $ids;
    }

    private function dashboards(): WorkspaceDashboardsInterface
    {
        return self::getContainer()->get(WorkspaceDashboardsInterface::class);
    }

    private function exporter(): PackageExporter
    {
        return self::getContainer()->get(PackageExporter::class);
    }
}
