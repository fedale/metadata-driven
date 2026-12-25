<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Package;

use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemDto;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemKind;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationSectionDto;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Metadata\Contract\WorkspaceNavigationInterface;
use App\Module\Package\Application\Command\ExportPackageCommand;
use App\Module\Package\Application\InstallReport;
use App\Module\Package\Application\PackageExporter;
use App\Module\Package\Application\PackageInstaller;
use App\Module\Package\Application\Upgrade\PackageUpgrader;
use App\Module\Package\Domain\Exception\InstallRefused;
use App\Module\Package\Domain\Exception\InvalidExport;
use App\Module\Package\Domain\Exception\UpgradeRefused;
use App\Tests\Support\ExamplePackage;
use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\Package;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Navigation in a package (phase 3 of docs/internal/app-package-plan.md; the example package
 * with two sections and a hidden object, built here): created at install, upgraded three-way
 * with what an admin did to the workspace's navigation kept, exported back.
 */
final class PackageNavigationTest extends KernelTestCase
{
    private const array SHOP = ['id' => 'acme.navigation.shop', 'name' => 'shop', 'label' => 'Shop', 'items' => [['object' => 'acme.product'], ['view' => 'acme.product.grid.main'], ['form' => 'acme.catalogue']]];

    private const array CATALOG = ['id' => 'acme.navigation.catalog', 'name' => 'catalog', 'label' => 'Catalog', 'items' => [['object' => 'acme.category']]];

    private const array NAVIGATION = ['sections' => [self::SHOP, self::CATALOG], 'hidden' => ['acme.tag']];

    public function testInstallsTheSectionsAndHidesTheObjects(): void
    {
        $report = $this->install();

        self::assertSame(['shop', 'catalog'], $report->sections);
        self::assertSame([
            'shop' => ['Shop', ['object:product', 'view:product/main', 'form:catalogue']],
            'catalog' => ['Catalog', ['object:category']],
        ], $this->sections());
        self::assertSame(['tag'], $this->hidden());
    }

    public function testReadsTheNavigationBackAsInstalled(): void
    {
        $this->install();

        $navigation = $this->exporter()->ownedState('acme/shop')->documentsOf(DocumentKind::Navigation);
        self::assertSame(self::NAVIGATION, $navigation[0]->spec ?? null);
        $preview = self::getContainer()->get(PackageUpgrader::class)->preview($this->package(self::NAVIGATION, '1.0.1'));
        self::assertSame([[], [], []], [$preview->changes, $preview->conflicts, $preview->refusals]);
    }

    public function testASectionNameTheWorkspaceHasRefusesTheInstall(): void
    {
        $this->navigation()->createSection('catalog', 'Catalog');

        try {
            $this->install();
            self::fail('A collision.');
        } catch (InstallRefused $e) {
            self::assertSame(['navigation/shop.yaml: spec.sections.1.name: This instance already has a navigation section "catalog".'], array_map(strval(...), $e->reasons));
        }
        self::assertFalse(self::getContainer()->get(MetadataRegistryInterface::class)->hasObject('product'));
    }

    public function testAnUnchangedNavigationKeepsWhatTheAdminDid(): void
    {
        $this->install();
        $navigation = $this->navigation();
        [$shop, $catalog] = $navigation->sections();
        $local = $navigation->createSection('office', 'Office');
        $navigation->moveSection($local, 1);
        $navigation->moveItem($shop->items[2]->id, $shop->id, 0);
        $navigation->moveItem($catalog->items[0]->id, $local, 0);

        $this->upgrade($this->package(self::NAVIGATION, '1.0.1'));

        self::assertSame([
            'shop' => ['Shop', ['form:catalogue', 'object:product', 'view:product/main']],
            'office' => ['Office', ['object:category']],
            'catalog' => ['Catalog', []],
        ], $this->sections());
    }

    public function testAnUpgradeRenamesRelabelsAndRefillsTheSections(): void
    {
        $this->install();
        $navigation = $this->navigation();
        $shop = $navigation->sections()[0];
        $supplier = self::getContainer()->get(MetadataManagerInterface::class)->createObject('supplier', 'Supplier', 'Suppliers');
        $navigation->addItem($shop->id, NavigationItemKind::Object, $supplier);
        $office = $navigation->createSection('office', 'Office');
        $navigation->moveSection($office, 1);

        // The catalog first, renamed; the shop relabelled, its view dropped, its form first.
        $this->upgrade($this->package([
            'sections' => [
                ['name' => 'categories'] + self::CATALOG,
                ['label' => 'Store', 'items' => [['form' => 'acme.catalogue'], ['object' => 'acme.product']]] + self::SHOP,
            ],
        ], '1.1.0'));

        // The office stays between the package's two; the supplier, which no id names, after
        // the package's items.
        self::assertSame([
            'categories' => ['Catalog', ['object:category']],
            'office' => ['Office', []],
            'shop' => ['Store', ['form:catalogue', 'object:product', 'object:supplier']],
        ], $this->sections());
        self::assertSame([], $this->hidden());
    }

    public function testASectionBothChangedIsAConflict(): void
    {
        $this->install();
        $navigation = $this->navigation();
        $catalog = $navigation->sections()[1];
        $office = $navigation->createSection('office', 'Office');
        $navigation->moveItem($catalog->items[0]->id, $office, 0);

        try {
            $this->upgrade($this->package(['sections' => [self::SHOP, ['name' => 'categories'] + self::CATALOG]], '1.1.0'));
            self::fail('A conflict.');
        } catch (UpgradeRefused $e) {
            self::assertSame(['navigation/shop.yaml: change navigation section acme.navigation.catalog, changed here too'], array_map(strval(...), $e->reasons));
        }
    }

    public function testASectionChangedHereIsStillTheAdminsAfterAnUpgrade(): void
    {
        $this->install();
        $navigation = $this->navigation();
        $catalog = $navigation->sections()[1];
        $office = $navigation->createSection('office', 'Office');
        $navigation->moveItem($catalog->items[0]->id, $office, 0);
        // The other section changes, and is the package's still.
        $this->upgrade($this->package(['sections' => [['label' => 'Store'] + self::SHOP, self::CATALOG]] + self::NAVIGATION, '1.0.1'));
        $this->upgrade($this->package(['sections' => [['label' => 'Market'] + self::SHOP, self::CATALOG]] + self::NAVIGATION, '1.0.2'));
        self::assertSame('Market', $this->sections()['shop'][0]);

        $this->expectExceptionMessage('navigation/shop.yaml: change navigation section acme.navigation.catalog, changed here too');
        $this->upgrade($this->package(['sections' => [['label' => 'Market'] + self::SHOP, ['label' => 'Categories'] + self::CATALOG]] + self::NAVIGATION, '1.0.3'));
    }

    public function testASectionTheNewVersionDropsIsDeleted(): void
    {
        $this->install();

        $this->upgrade($this->package(['sections' => [self::SHOP]], '1.1.0'));

        self::assertSame(['shop'], array_keys($this->sections()));
        self::assertSame([], $this->hidden());
        $this->upgrade($this->package(null, '2.0.0'));
        self::assertSame([], $this->sections());
    }

    public function testExportsTheSectionsWithTheirIds(): void
    {
        $this->install();

        $package = $this->exporter()->export(new ExportPackageCommand('acme/shop', '1.1.0', ['category', 'product', 'tag'], ['catalogue'], sections: ['catalog', 'shop']));

        $navigation = $package->documentsOf(DocumentKind::Navigation);
        self::assertSame('navigation/shop.yaml', $navigation[0]->path ?? null);
        self::assertSame(self::NAVIGATION, $navigation[0]->spec);
    }

    public function testAnExportRefusesASectionItCantCarry(): void
    {
        $this->install();
        $navigation = $this->navigation();
        $navigation->createSection('empty', 'Empty');
        $supplier = self::getContainer()->get(MetadataManagerInterface::class)->createObject('supplier', 'Supplier', 'Suppliers');
        $office = $navigation->createSection('office', 'Office');
        $navigation->addItem($office, NavigationItemKind::Object, $supplier);

        self::assertSame('The navigation has no section "reports".', $this->exportError([], ['reports']));
        self::assertSame('Section "empty" lists nothing: a package\'s section lists at least one object, form, grid view or dashboard.', $this->exportError([], ['empty']));
        self::assertSame('Section "office" lists object "supplier", which is not exported: add it to the export, or take it out of the section first.', $this->exportError([], ['office']));
        self::assertSame('Section "shop" belongs to the installed package acme/shop: export it with that one.', $this->exportError([], ['shop']));
        // The installed package's items: the export requires it.
        $navigation->hideObject($this->objectId('tag'), false);
        $navigation->addItem($office, NavigationItemKind::Object, $this->objectId('tag'));
        $manifest = $this->exporter()->export(new ExportPackageCommand('acme/other', '1.0.0', ['supplier'], sections: ['office']))->manifest;
        self::assertSame('^1.0', \is_array($manifest->spec['requires'] ?? null) ? $manifest->spec['requires']['acme/shop'] ?? null : null);
    }

    /**
     * The example package with a Navigation document of the spec given (none for null).
     *
     * @param array<string, mixed>|null $navigation
     */
    private function package(?array $navigation = self::NAVIGATION, ?string $version = null): Package
    {
        $fixture = ExamplePackage::package();
        $documents = array_values(array_filter($fixture->documents, static fn (Document $document): bool => null === $version || DocumentKind::Seed !== $document->kind));
        if (null !== $navigation) {
            $documents[] = new Document(DocumentKind::Navigation, 'acme.navigation', $navigation, 'navigation/shop.yaml');
        }
        $spec = $fixture->manifest->spec;
        $spec['resources'] = [...(\is_array($spec['resources'] ?? null) ? $spec['resources'] : []), 'navigation/*.yaml'];
        if (null !== $version) {
            $spec['version'] = $version;
        }

        return new Package(new Document($fixture->manifest->kind, $fixture->manifest->id, $spec, $fixture->manifest->path), $documents, $fixture->directory);
    }

    private function install(): InstallReport
    {
        return self::getContainer()->get(PackageInstaller::class)->install($this->package(), ExamplePackage::DIRECTORY);
    }

    private function upgrade(Package $package): void
    {
        self::getContainer()->get(PackageUpgrader::class)->upgrade($package, ExamplePackage::DIRECTORY);
    }

    /**
     * Why an export is refused; '' when it isn't.
     *
     * @param list<string> $objects
     * @param list<string> $sections
     */
    private function exportError(array $objects, array $sections): string
    {
        try {
            $this->exporter()->export(new ExportPackageCommand('acme/other', '1.0.0', $objects, sections: $sections));
        } catch (InvalidExport $e) {
            return $e->getMessage();
        }

        return '';
    }

    /**
     * The workspace's sections in their order: name => [label, items as "<kind>:<name>"].
     *
     * @return array<string, array{string, list<string>}>
     */
    private function sections(): array
    {
        $names = [];
        foreach (self::getContainer()->get(MetadataRegistryInterface::class)->allObjects() as $object) {
            $names['object:'.$object->id] = 'object:'.$object->name;
            foreach ($object->views as $view) {
                $names['view:'.$view->id] = \sprintf('view:%s/%s', $object->name, $view->name);
            }
        }
        foreach (self::getContainer()->get(MetadataRegistryInterface::class)->allForms() as $form) {
            $names['form:'.$form->id] = 'form:'.$form->name;
        }

        return array_combine(
            array_map(static fn (NavigationSectionDto $section): string => $section->name, $this->navigation()->sections()),
            array_map(static fn (NavigationSectionDto $section): array => [$section->label, array_map(static fn (NavigationItemDto $item): string => $names[$item->kind->value.':'.$item->targetId] ?? '?', $section->items)], $this->navigation()->sections()),
        );
    }

    /**
     * @return list<string> the names of the hidden objects
     */
    private function hidden(): array
    {
        $hidden = array_flip($this->navigation()->hiddenObjects());
        $names = [];
        foreach (self::getContainer()->get(MetadataRegistryInterface::class)->allObjects() as $object) {
            if (isset($hidden[$object->id])) {
                $names[] = $object->name;
            }
        }
        sort($names);

        return $names;
    }

    private function objectId(string $name): string
    {
        foreach (self::getContainer()->get(MetadataRegistryInterface::class)->allObjects() as $object) {
            if ($object->name === $name) {
                return $object->id;
            }
        }
        self::fail(\sprintf('No object "%s".', $name));
    }

    private function navigation(): WorkspaceNavigationInterface
    {
        return self::getContainer()->get(WorkspaceNavigationInterface::class);
    }

    private function exporter(): PackageExporter
    {
        return self::getContainer()->get(PackageExporter::class);
    }
}
