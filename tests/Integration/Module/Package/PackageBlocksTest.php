<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Package;

use App\Module\Access\Contract\AccessSetupInterface;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Block\Application\Layouts;
use App\Module\Block\Contract\PackagedBlocksInterface;
use App\Module\Block\Domain\Model\Area;
use App\Module\Block\Domain\Model\Region;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Metadata\Contract\MetadataTranslationsInterface;
use App\Module\Package\Application\Command\ExportPackageCommand;
use App\Module\Package\Application\InstallReport;
use App\Module\Package\Application\PackageExporter;
use App\Module\Package\Application\PackageInstaller;
use App\Module\Package\Application\Uninstall\PackageUninstaller;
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
 * Blocks in a package (the example package with a role, a dashboard, a menu opening each kind of
 * thing, a text placing the tile, and a form placing the text): installed whatever names what, read
 * back, upgraded three-way, exported and uninstalled. Never placed.
 */
final class PackageBlocksTest extends KernelTestCase
{
    private const array MENU = [
        'type' => 'menu',
        'label' => 'Shop',
        'visible_to' => ['acme.role.viewer', ['object' => 'acme.product', 'action' => 'update'], ['permission' => 'admin.metadata']],
        'folds' => true,
        'items' => [
            ['object' => 'acme.product', 'label' => 'All products'],
            ['view' => 'acme.product.grid.main'],
            ['form' => 'acme.catalogue', 'label' => 'New entry'],
            ['dashboard' => 'acme.dashboard.overview'],
            ['page' => 'members', 'visible_to' => [['permission' => 'admin.members']]],
            ['url' => 'https://example.com/help', 'label' => 'Help'],
        ],
    ];

    private const array WELCOME = ['type' => 'text', 'label' => 'Welcome', 'text' => "Hello, *all*.\n\n{block:products_now}\n\n{block:records}\n"];

    private const array TILE = ['type' => 'tile', 'label' => 'Products now', 'dashboard' => 'acme.dashboard.overview', 'tile' => 'Products'];

    private const array BLOCKS = ['shop_menu' => self::MENU, 'welcome' => self::WELCOME, 'products_now' => self::TILE];

    private const array ITALIAN = ['block.shop_menu.label' => 'Negozio', 'block.shop_menu.item.object.acme.product' => 'Tutti i prodotti', 'block.shop_menu.item.form.acme.catalogue' => 'Nuova voce'];

    protected function setUp(): void
    {
        // The permissions of the application, as every workspace has them.
        self::getContainer()->get(AccessSetupInterface::class)->syncAll();
    }

    public function testInstallsTheBlocksWithTheNamesOfTheInstance(): void
    {
        $report = $this->install();

        self::assertSame(['shop_menu', 'welcome', 'products_now'], $report->blocks);
        self::assertSame([
            'type' => 'menu',
            'label' => 'Shop',
            'visible_to' => ['ROLE_SHOP_VIEWER', 'record.product.update', 'admin.metadata'],
            'folds' => true,
            'items' => [
                ['object' => 'product', 'label' => 'All products'],
                ['view' => 'product.main'],
                ['form' => 'catalogue', 'label' => 'New entry'],
                ['dashboard' => 'overview'],
                ['page' => 'members', 'visible_to' => ['admin.members']],
                ['url' => 'https://example.com/help', 'label' => 'Help'],
            ],
        ], $this->definitions()['shop_menu']);
        self::assertSame(['type' => 'tile', 'label' => 'Products now', 'dashboard' => 'overview', 'tile' => 'Products'], $this->definitions()['products_now']);
        self::assertSame(self::WELCOME, $this->definitions()['welcome']);
        self::assertEquals(['block.shop_menu.label' => 'Negozio', 'block.shop_menu.item.object.product' => 'Tutti i prodotti', 'block.shop_menu.item.form.catalogue' => 'Nuova voce'], $this->italian());
        foreach ($this->blocks()->all() as $id => $block) {
            self::assertSame([], self::getContainer()->get(Layouts::class)->placesOf($id), $block->name.' is the workspace\'s to place.');
        }
    }

    public function testReadsTheBlocksBackAsInstalled(): void
    {
        $this->install();
        // The admin's names are theirs, the ids say it is the same thing.
        self::getContainer()->get(MetadataManagerInterface::class)->renameObject('tag', 'label');

        $preview = self::getContainer()->get(PackageUpgrader::class)->preview($this->package(version: '1.0.1'));
        self::assertSame([[], []], [$preview->conflicts, $preview->refusals]);
        self::assertSame([], array_values(array_filter(array_map(strval(...), $preview->changes), static fn (string $change): bool => str_contains($change, 'block'))));
    }

    public function testANameTheWorkspaceHasRefusesTheInstall(): void
    {
        $this->saveLocal('welcome', ['type' => 'text', 'label' => 'Mine', 'text' => 'Mine.']);

        try {
            $this->install();
            self::fail('A collision.');
        } catch (InstallRefused $e) {
            self::assertSame(['blocks/welcome.yaml: spec.name: This instance already has a block "welcome".'], array_map(strval(...), $e->reasons));
        }
        self::assertFalse(self::getContainer()->get(MetadataRegistryInterface::class)->hasObject('product'));
    }

    public function testADefinitionTheAppRefusesInstallsNothing(): void
    {
        foreach ([
            'products_now' => [['tile' => 'Sales'] + self::TILE, 'tile: the dashboard "overview" has no tile "Sales"; it has "Products".'],
            'welcome' => [['text' => '{block:nowhere}'] + self::WELCOME, 'text: there is no block "nowhere" to place.'],
            'shop_menu' => [['items' => [['page' => 'secrets']]] + self::MENU, 'items.1.page: there is no "secrets" to open.'],
        ] as $name => [$definition, $problem]) {
            try {
                $this->install($this->package([$name => $definition] + self::BLOCKS, []));
                self::fail('Refused.');
            } catch (InstallRefused $e) {
                self::assertSame([\sprintf('blocks/%s.yaml: spec.definition: %s', $name, $problem)], array_map(strval(...), $e->reasons));
            }
        }
        self::assertFalse(self::getContainer()->get(MetadataRegistryInterface::class)->hasObject('product'));
        self::assertSame([], $this->definitions());
    }

    public function testAnUpgradeChangesAddsAndRemovesAndKeepsThePlaces(): void
    {
        $this->install();
        $menu = $this->id('shop_menu');
        $layouts = self::getContainer()->get(Layouts::class);
        $layouts->place(Region::Sidebar, Area::Every, $menu);
        self::getContainer()->get(MetadataManagerInterface::class)->renameObject('product', 'item');
        self::assertSame('Tutti i prodotti', $this->italian()['block.shop_menu.item.object.item'] ?? null);

        $changed = ['items' => [['object' => 'acme.product', 'label' => 'Every product'], ['object' => 'acme.tag', 'label' => 'Tags']]] + self::MENU;
        $italian = ['block.shop_menu.label' => 'Bottega', 'block.shop_menu.item.object.acme.product' => 'Ogni prodotto', 'block.shop_menu.item.object.acme.tag' => 'Etichette', 'block.hours.label' => 'Orari'];
        // The form places the new block, and no longer the one that goes.
        $this->upgrade($this->package(['shop_menu' => $changed, 'hours' => ['type' => 'text', 'label' => 'Hours', 'text' => 'From nine to five.']], $italian, '2.0.0', placed: 'hours'));

        self::assertSame(['hours', 'shop_menu'], $this->sortedNames());
        self::assertSame([$menu, ['item', 'tag']], [$this->id('shop_menu'), array_column((array) $this->definitions()['shop_menu']['items'], 'object')]);
        self::assertSame([['area' => 'every', 'region' => 'sidebar']], $layouts->placesOf($menu), 'Where it is stays the workspace\'s.');
        self::assertEquals(['block.shop_menu.label' => 'Bottega', 'block.shop_menu.item.object.item' => 'Ogni prodotto', 'block.shop_menu.item.object.tag' => 'Etichette', 'block.hours.label' => 'Orari'], $this->italian());
        self::assertSame(['acme.block.hours', 'acme.block.shop_menu'], $this->ownedBlocks());

        $this->upgrade($this->package([], [], '3.0.0', placed: null));
        self::assertSame([[], []], [$this->definitions(), $this->ownedBlocks()]);
    }

    public function testABlockChangedHereIsKeptAndAConflictWhenBothDid(): void
    {
        $this->install();
        $mine = ['label' => 'Our shop'] + $this->definitions()['shop_menu'];
        $this->blocks()->save($this->id('shop_menu'), $mine);

        $this->upgrade($this->package(version: '1.0.1'));
        self::assertEquals($mine, $this->definitions()['shop_menu']);

        $this->expectException(UpgradeRefused::class);
        $this->expectExceptionMessage('blocks/shop_menu.yaml: change block acme.block.shop_menu, changed here too');
        $this->upgrade($this->package(['shop_menu' => ['label' => 'The shop'] + self::MENU] + self::BLOCKS, version: '1.0.2'));
    }

    public function testAnUpgradeRefusesWhatWouldBreakATokenOfTheWorkspace(): void
    {
        $this->install();
        $this->saveLocal('ours', ['type' => 'text', 'label' => 'Ours', 'text' => '{block:shop_menu}']);
        $others = self::BLOCKS;
        unset($others['shop_menu']);

        self::assertSame(['{block:shop_menu} is still placed by block ours: remove the tokens first.'], $this->upgradeRefusals($this->package($others, [], '2.0.0')));
        self::assertSame(
            ['blocks/menu.yaml: block acme.block.shop_menu: its name changed: the name of a block is fixed once it exists.'],
            $this->upgradeRefusals($this->package($others + ['menu' => self::MENU], [], '2.0.0', ids: ['menu' => 'shop_menu'])),
        );
        self::assertSame(
            ['blocks/ours.yaml: block acme.block.ours: this instance already has a block "ours".'],
            $this->upgradeRefusals($this->package(self::BLOCKS + ['ours' => self::TILE], self::ITALIAN, '1.1.0')),
        );
        self::assertSame(['ours', 'products_now', 'shop_menu', 'welcome'], $this->sortedNames());
    }

    public function testExportsTheBlocksWithTheirIds(): void
    {
        $this->install();

        $package = $this->exporter()->export(new ExportPackageCommand('acme/shop', '1.1.0', ['category', 'product', 'tag'], ['catalogue'], roles: ['ROLE_SHOP_VIEWER'], dashboards: ['overview'], blocks: ['shop_menu', 'welcome', 'products_now']));

        $documents = [];
        foreach ($package->documentsOf(DocumentKind::Block) as $block) {
            $documents[$block->id] = $block->spec['definition'] ?? null;
        }
        self::assertSame(['acme.block.shop_menu' => self::MENU, 'acme.block.welcome' => self::WELCOME, 'acme.block.products_now' => self::TILE], $documents);
        $italian = array_find($package->documentsOf(DocumentKind::Translations), static fn (Document $document): bool => 'it' === $document->spec['locale']);
        self::assertIsArray($italian?->spec['entries'] ?? null);
        self::assertEquals(self::ITALIAN, array_intersect_key($italian->spec['entries'], self::ITALIAN));
    }

    public function testAnExportRefusesABlockItCantCarry(): void
    {
        $this->install();
        self::getContainer()->get(MetadataManagerInterface::class)->createObject('supplier', 'Supplier', 'Suppliers');
        self::getContainer()->get(WorkspaceRolesInterface::class)->createRole('ROLE_BUYER', null, []);
        $this->saveLocal('buying', ['type' => 'menu', 'label' => 'Buying', 'visible_to' => ['ROLE_BUYER'], 'items' => [['object' => 'supplier'], ['view' => 'product.main'], ['form' => 'catalogue']]]);
        $this->saveLocal('around', ['type' => 'text', 'label' => 'Around', 'text' => "{block:buying}\n\n{block:products_now}"]);

        self::assertSame('There is no block "reports".', $this->exportError([], ['reports']));
        self::assertSame('Block "welcome" belongs to the installed package acme/shop: export it with that one.', $this->exportError([], ['welcome']));
        self::assertSame('Block "buying" names role "ROLE_BUYER", which is not exported: add it to the export, or take it out of the block first.', $this->exportError(['supplier'], ['buying']));
        self::assertSame('Block "buying" names object "supplier", which is not exported: add it to the export, or take it out of the block first.', $this->exportError([], ['buying'], ['ROLE_BUYER']));
        self::assertSame('Block "around" places block "buying", which is not exported: add it to the export, or remove its token first.', $this->exportError([], ['around']));
        // What the installed package has: the export requires it.
        $manifest = $this->exporter()->export(new ExportPackageCommand('acme/other', '1.0.0', ['supplier'], roles: ['ROLE_BUYER'], blocks: ['buying', 'around']))->manifest;
        self::assertSame('^1.0', \is_array($manifest->spec['requires'] ?? null) ? $manifest->spec['requires']['acme/shop'] ?? null : null);
    }

    public function testAPackageOpensWhatThePackageItRequiresHas(): void
    {
        $this->install();
        $menu = ['type' => 'menu', 'label' => 'Extra', 'visible_to' => ['acme.role.viewer'], 'items' => [['view' => 'acme.product.grid.main', 'label' => 'The shop\'s'], ['dashboard' => 'acme.dashboard.overview']]];
        self::getContainer()->get(MetadataManagerInterface::class)->renameObject('product', 'item');
        $this->install(new Package(
            new Document(DocumentKind::Package, 'other/extra', ['version' => '1.0.0', 'label' => 'Extra', 'license' => 'MIT', 'requires' => ['format' => 'metadata-driven/v2', 'acme/shop' => '^1.0'], 'resources' => ['blocks/*.yaml', 'translations/*.yaml']], 'package.yaml'),
            [
                new Document(DocumentKind::Block, 'other.block.extra', ['name' => 'extra', 'definition' => $menu], 'blocks/extra.yaml'),
                new Document(DocumentKind::Block, 'other.block.around', ['name' => 'around', 'definition' => ['type' => 'text', 'label' => 'Around', 'text' => '{block:shop_menu}']], 'blocks/around.yaml'),
                new Document(DocumentKind::Translations, 'other.translations.it', ['locale' => 'it', 'entries' => ['block.extra.item.view.acme.product.grid.main' => 'Del negozio']], 'translations/it.yaml'),
            ],
        ));

        self::assertSame([['view' => 'item.main', 'label' => 'The shop\'s'], ['dashboard' => 'overview']], $this->definitions()['extra']['items']);
        self::assertSame('Del negozio', $this->italian()['block.extra.item.view.item.main'] ?? null);
    }

    public function testUninstallingTakesTheBlocksUnlessTheWorkspacePlacesOne(): void
    {
        $this->install();
        $uninstaller = self::getContainer()->get(PackageUninstaller::class);
        $layouts = self::getContainer()->get(Layouts::class);
        $menu = $this->id('shop_menu');
        $layouts->place(Region::Sidebar, Area::Every, $menu);
        $this->saveLocal('ours', ['type' => 'text', 'label' => 'Ours', 'text' => '{block:shop_menu}']);

        $preview = $uninstaller->preview('acme/shop');
        self::assertSame(['{block:shop_menu} is still placed by block ours: remove the tokens first.'], array_map(strval(...), $preview->refusals));
        self::assertEqualsCanonicalizing(['shop_menu', 'welcome', 'products_now'], $preview->blocks);
        self::assertSame($menu, $this->id('shop_menu'));

        self::assertSame([], $this->blocks()->delete([$this->id('ours')]));
        self::assertSame([], $uninstaller->preview('acme/shop')->refusals);
        $uninstaller->uninstall('acme/shop');
        self::assertSame([[], []], [$this->definitions(), $layouts->placesOf($menu)]);
        $this->install();
        self::assertSame(['products_now', 'shop_menu', 'welcome'], $this->sortedNames());
    }

    /**
     * The example package with a role, a dashboard, the blocks given and their Italian texts, its form
     * view and its form placing one of them.
     *
     * @param array<string, array<string, mixed>> $blocks  definitions by name
     * @param array<string, string>               $italian
     * @param array<string, string>               $ids     the last part of a block's id, when not its name
     */
    private function package(array $blocks = self::BLOCKS, array $italian = self::ITALIAN, ?string $version = null, array $ids = [], ?string $placed = 'welcome'): Package
    {
        $fixture = ExamplePackage::package();
        $token = null === $placed ? '' : \sprintf('{block:%s}', $placed);
        $documents = [];
        foreach ($fixture->documents as $document) {
            if (DocumentKind::Seed === $document->kind) {
                continue;
            }
            $spec = $document->spec;
            if (DocumentKind::Translations === $document->kind && 'it' === $spec['locale']) {
                $spec['entries'] = [...(\is_array($spec['entries'] ?? null) ? $spec['entries'] : []), ...$italian];
            }
            if ('acme.product.form.main' === $document->id) {
                $spec['source'] = '<div>'.$token.'</div>'.(\is_string($spec['source']) ? $spec['source'] : '');
            }
            if ('acme.catalogue' === $document->id && \is_array($spec['definition'] ?? null)) {
                $spec['definition']['layout'] = '<p>{title}</p>'.$token;
            }
            $documents[] = new Document($document->kind, $document->id, $spec, $document->path);
        }
        $documents[] = new Document(DocumentKind::Role, 'acme.role.viewer', ['name' => 'ROLE_SHOP_VIEWER', 'label' => 'Shop viewer', 'records' => [['object' => 'acme.product', 'actions' => ['read']]]], 'roles/viewer.yaml');
        $documents[] = new Document(DocumentKind::Dashboard, 'acme.dashboard.overview', ['name' => 'overview', 'definition' => ['label' => 'Overview', 'tiles' => [['type' => 'number', 'label' => 'Products', 'object' => 'acme.product']]]], 'dashboards/overview.yaml');
        foreach ($blocks as $name => $definition) {
            $documents[] = new Document(DocumentKind::Block, 'acme.block.'.($ids[$name] ?? $name), ['name' => $name, 'definition' => $definition], \sprintf('blocks/%s.yaml', $name));
        }
        $spec = $fixture->manifest->spec;
        $spec['resources'] = [...(\is_array($spec['resources'] ?? null) ? $spec['resources'] : []), 'dashboards/*.yaml', 'blocks/*.yaml', 'roles/*.yaml'];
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
     * @return list<string>
     */
    private function upgradeRefusals(Package $package): array
    {
        try {
            $this->upgrade($package);
        } catch (UpgradeRefused $e) {
            return array_map(strval(...), $e->reasons);
        }

        return [];
    }

    /**
     * Why an export is refused; '' when it isn't.
     *
     * @param list<string> $objects
     * @param list<string> $blocks
     * @param list<string> $roles
     */
    private function exportError(array $objects, array $blocks, array $roles = []): string
    {
        try {
            $this->exporter()->export(new ExportPackageCommand('acme/other', '1.0.0', $objects, roles: $roles, blocks: $blocks));
        } catch (InvalidExport $e) {
            return $e->getMessage();
        }

        return '';
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function saveLocal(string $name, array $definition): void
    {
        $this->blocks()->save($this->blocks()->reserve($name), $definition);
    }

    /**
     * @return array<string, array<string, mixed>> the workspace's blocks, by name
     */
    private function definitions(): array
    {
        $definitions = [];
        foreach ($this->blocks()->all() as $block) {
            $definitions[$block->name] = $block->definition;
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
        foreach ($this->blocks()->all() as $block) {
            if ($name === $block->name) {
                return $block->id;
            }
        }
        self::fail(\sprintf('No block "%s".', $name));
    }

    /**
     * @return array<string, string> the blocks' own
     */
    private function italian(): array
    {
        $texts = [];
        foreach (self::getContainer()->get(MetadataTranslationsInterface::class)->entries('it') as $entry) {
            if (null !== $entry->translation && str_starts_with($entry->key, 'block.')) {
                $texts[$entry->key] = $entry->translation;
            }
        }

        return $texts;
    }

    /**
     * @return list<string> the ids of the package's blocks
     */
    private function ownedBlocks(): array
    {
        $ids = [];
        foreach (self::getContainer()->get(PackageItemRepository::class)->itemsOf('acme/shop') as $item) {
            if (ItemKind::Block === $item->getKind()) {
                $ids[] = $item->getItemId();
            }
        }
        sort($ids);

        return $ids;
    }

    private function blocks(): PackagedBlocksInterface
    {
        return self::getContainer()->get(PackagedBlocksInterface::class);
    }

    private function exporter(): PackageExporter
    {
        return self::getContainer()->get(PackageExporter::class);
    }
}
