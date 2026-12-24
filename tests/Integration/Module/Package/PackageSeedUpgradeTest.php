<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Package;

use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Package\Application\PackageInstaller;
use App\Module\Package\Application\Upgrade\PackageUpgrader;
use App\Module\Package\Application\Upgrade\Strategy;
use App\Module\Package\Application\Upgrade\UpgradeReport;
use App\Module\Package\Domain\Exception\UpgradeRefused;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Tests\Support\ExamplePackage;
use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\Package;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Upgrades the records of the example package's seeds: its products made a managed seed, its
 * tags left a `once` one.
 */
final class PackageSeedUpgradeTest extends KernelTestCase
{
    private const array CHAIR = ['sku' => 'OSL-01', 'name' => 'Oslo chair', 'kind' => 'chair', 'seats' => '4', 'category' => 'Chairs', 'tags' => 'new|wood', 'photo' => 'files/products/oslo.png'];
    private const array TABLE = ['sku' => 'BRG-02', 'name' => 'Bergen table', 'kind' => 'table', 'category' => 'Tables', 'tags' => 'wood'];

    protected function setUp(): void
    {
        self::getContainer()->get(PackageInstaller::class)->install($this->version('1.0.0', [self::CHAIR, self::TABLE]), ExamplePackage::DIRECTORY);
    }

    public function testKeepsTheRecordsInLineWithTheNewVersion(): void
    {
        $report = $this->upgrade($this->version('1.1.0', [
            ['name' => 'Oslo armchair'] + self::CHAIR,
            ['sku' => 'KAR-03', 'name' => 'Karl stool', 'kind' => 'chair', 'seats' => 1, 'category' => 'Chairs', 'tags' => ['new']],
        ]));

        self::assertEqualsCanonicalizing([
            'seeds/product.yaml: update record OSL-01',
            'seeds/product.yaml: create record KAR-03',
            'seeds/product.yaml: delete record BRG-02',
        ], array_map(strval(...), $report->applied));
        $products = $this->products();
        self::assertSame(['KAR-03', 'OSL-01'], array_keys($products));
        self::assertSame('Oslo armchair', $products['OSL-01']->values['name']);
        self::assertSame(1, $products['KAR-03']->values['seats']);
    }

    public function testStopsAtARecordTheUserChangedToo(): void
    {
        $this->rename('OSL-01', 'Oslo deluxe');
        $newVersion = $this->version('1.1.0', [['name' => 'Oslo armchair'] + self::CHAIR, self::TABLE]);

        try {
            $this->upgrade($newVersion);
            self::fail('A record both changed must stop the upgrade.');
        } catch (UpgradeRefused $e) {
            self::assertSame(['seeds/product.yaml: record OSL-01, changed in this version, was changed here too'], array_map(strval(...), $e->reasons));
        }

        self::assertSame(['seeds/product.yaml: record OSL-01, changed in this version, was changed here too'], array_map(strval(...), $this->upgrade($newVersion, Strategy::Keep)->kept));
        self::assertSame('Oslo deluxe', $this->products()['OSL-01']->values['name']);
    }

    public function testTheNewVersionWinsWhenAskedTo(): void
    {
        $this->rename('OSL-01', 'Oslo deluxe');

        $this->upgrade($this->version('1.1.0', [['name' => 'Oslo armchair'] + self::CHAIR, self::TABLE]), Strategy::Overwrite);

        self::assertSame('Oslo armchair', $this->products()['OSL-01']->values['name']);
    }

    public function testARecordTheUserChangedIsNotRemoved(): void
    {
        $this->rename('BRG-02', 'Bergen long table');

        $this->assertConflict($this->version('1.1.0', [self::CHAIR]), 'seeds/product.yaml: record BRG-02, removed in this version, was changed here');
    }

    public function testARecordChangedHereIsStillTheUsersAfterAnUpgrade(): void
    {
        $this->rename('OSL-01', 'Oslo deluxe');
        self::assertSame([], self::onRecords($this->upgrade($this->version('1.0.1', [self::CHAIR, self::TABLE]))));

        $renamed = [['name' => 'Oslo armchair'] + self::CHAIR, self::TABLE];
        $this->assertConflict($this->version('1.0.2', $renamed), 'seeds/product.yaml: record OSL-01, changed in this version, was changed here too');

        // Kept once, not asked again until a version changes the record again.
        $this->upgrade($this->version('1.0.2', $renamed), Strategy::Keep);
        self::assertSame([], self::onRecords($this->upgrade($this->version('1.0.3', $renamed))));
        $again = [['name' => 'Oslo seat'] + self::CHAIR, self::TABLE];
        $this->assertConflict($this->version('1.0.4', $again), 'seeds/product.yaml: record OSL-01, changed in this version, was changed here too');

        // Overwritten, it is the package's again.
        $this->upgrade($this->version('1.0.4', $again), Strategy::Overwrite);
        self::assertSame(['seeds/product.yaml: update record OSL-01'], self::onRecords($this->upgrade($this->version('1.0.5', [self::CHAIR, self::TABLE]))));
    }

    public function testARecordOfTheUsersOwnStaysTheirsOnceKept(): void
    {
        self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('product', ['sku' => 'KAR-03', 'name' => 'My stool']));
        $stool = ['sku' => 'KAR-03', 'name' => 'Karl stool', 'kind' => 'chair'];

        $this->upgrade($this->version('1.0.1', [self::CHAIR, self::TABLE, $stool]), Strategy::Keep);

        $this->assertConflict($this->version('1.0.2', [self::CHAIR, self::TABLE, ['name' => 'Karl seat'] + $stool]), 'seeds/product.yaml: record KAR-03, changed in this version, was changed here too');
        self::assertSame('My stool', $this->products()['KAR-03']->values['name']);
    }

    public function testARecordMadeHereUnderTheKeyOfAnotherIsTheUsers(): void
    {
        $records = self::getContainer()->get(RecordManagerInterface::class);
        $records->update($this->products()['BRG-02']->id, new RecordInput('product', ['sku' => 'BRG-09']));
        $this->upgrade($this->version('1.0.1', [self::CHAIR, self::TABLE]));
        $records->create(new RecordInput('product', ['sku' => 'BRG-02', 'name' => 'My table']));

        $this->assertConflict($this->version('1.0.2', [self::CHAIR, ['name' => 'Bergen desk'] + self::TABLE]), 'seeds/product.yaml: record BRG-02, changed in this version, was changed here too');
    }

    public function testLeavesTheRecordsOfAOnceSeedToTheUser(): void
    {
        $newVersion = $this->version('1.1.0', [self::CHAIR, self::TABLE], tags: [['name' => 'new'], ['name' => 'wood'], ['name' => 'oak']]);

        self::assertSame([], $this->upgrade($newVersion)->applied);
        $tags = array_map(static fn (RecordOutput $tag): mixed => $tag->values['name'], iterator_to_array(self::getContainer()->get(RecordFinderInterface::class)->each('tag'), false));
        self::assertEqualsCanonicalizing(['new', 'wood'], $tags);
    }

    public function testAFieldTheNewVersionRenamesChangesNoRecord(): void
    {
        $chair = ['code' => 'OSL-01', 'title' => 'Oslo chair'] + array_diff_key(self::CHAIR, ['sku' => true, 'name' => true]);
        $table = ['code' => 'BRG-02', 'title' => 'Bergen table'] + array_diff_key(self::TABLE, ['sku' => true, 'name' => true]);
        $names = ['acme.product.sku' => 'code', 'acme.product.name' => 'title'];

        $report = $this->upgrade($this->version('2.0.0', [$chair, $table], names: $names, key: 'code'));
        self::assertSame([], self::onRecords($report));

        // Followed by a change of one record, which is the only one written.
        $report = $this->upgrade($this->version('2.1.0', [['title' => 'Oslo armchair'] + $chair, $table], names: $names, key: 'code'));
        self::assertSame(['seeds/product.yaml: update record OSL-01'], self::onRecords($report));
        self::assertSame(['BRG-02' => 'Bergen table', 'OSL-01' => 'Oslo armchair'], array_map(static fn (RecordOutput $record): mixed => $record->values['title'], $this->products('code')));
    }

    public function testAFieldRenamedHereChangesNoRecord(): void
    {
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->renameField('product', 'sku', 'code');
        $metadata->renameField('product', 'name', 'title');

        // Untouched records are written, under the names they have here.
        $report = $this->upgrade($this->version('1.1.0', [['name' => 'Oslo armchair'] + self::CHAIR]));
        self::assertEqualsCanonicalizing(['seeds/product.yaml: update record OSL-01', 'seeds/product.yaml: delete record BRG-02'], self::onRecords($report));
        self::assertSame(['OSL-01' => 'Oslo armchair'], array_map(static fn (RecordOutput $record): mixed => $record->values['title'], $this->products('code')));
    }

    public function testARecordChangedUnderARenamedFieldIsStillAConflict(): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->renameField('product', 'name', 'title');
        self::getContainer()->get(RecordManagerInterface::class)->update($this->products()['OSL-01']->id, new RecordInput('product', ['title' => 'Oslo deluxe']));

        $this->assertConflict($this->version('1.1.0', [['name' => 'Oslo armchair'] + self::CHAIR, self::TABLE]), 'seeds/product.yaml: record OSL-01, changed in this version, was changed here too');
    }

    public function testAnObjectRenamedHereKeepsItsRecordsInLine(): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->renameObject('product', 'item');

        $report = $this->upgrade($this->version('1.1.0', [['name' => 'Oslo armchair'] + self::CHAIR, self::TABLE]));

        self::assertSame(['seeds/product.yaml: update record OSL-01'], self::onRecords($report));
        self::assertSame('Oslo armchair', $this->products(object: 'item')['OSL-01']->values['name']);
    }

    public function testAFieldArchivedHereIsLeftOutOfItsRecords(): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->archiveField('product', 'photo');

        // The table is left alone; the chair had a photo, gone from it: changed here.
        $newVersion = $this->version('1.1.0', [['name' => 'Oslo armchair'] + self::CHAIR, self::TABLE]);
        $this->assertConflict($newVersion, 'seeds/product.yaml: record OSL-01, changed in this version, was changed here too');
        self::assertSame(['seeds/product.yaml: update record OSL-01'], self::onRecords($this->upgrade($newVersion, Strategy::Overwrite)));
        self::assertSame('Oslo armchair', $this->products()['OSL-01']->values['name']);
    }

    /**
     * What an upgrade did to the records.
     *
     * @return list<string>
     */
    private static function onRecords(UpgradeReport $report): array
    {
        return array_values(array_filter(array_map(strval(...), $report->applied), static fn (string $change): bool => str_starts_with($change, 'seeds/')));
    }

    /**
     * The example package, its products a managed seed of these records, inline.
     *
     * @param list<array<string, mixed>>      $products
     * @param list<array<string, mixed>>|null $tags     the tags' records; null for the example's
     * @param array<string, string>           $names    field id => its new name in this version
     */
    private function version(string $version, array $products, ?array $tags = null, array $names = [], string $key = 'sku'): Package
    {
        $fixture = ExamplePackage::package();
        $documents = [];
        foreach ($fixture->documents as $document) {
            $spec = match ($document->path) {
                'seeds/product.yaml' => ['object' => 'acme.product', 'key' => $key, 'mode' => 'managed', 'records' => $products],
                'seeds/tag.yaml' => null === $tags ? $document->spec : ['records' => $tags] + $document->spec,
                default => $document->spec,
            };
            if ([] !== $names && 'objects/product.yaml' === $document->path && \is_array($spec['fields'])) {
                foreach ($spec['fields'] as $i => $field) {
                    if (\is_array($field) && \is_string($field['id'])) {
                        $spec['fields'][$i] = ['name' => $names[$field['id']] ?? $field['name']] + $field;
                    }
                }
            }
            if ([] !== $names && DocumentKind::View === $document->kind) {
                $spec['source'] = str_replace(['{name}', '{sku}', '- name', '- sku'], ['{title}', '{code}', '- title', '- code'], \is_string($spec['source']) ? $spec['source'] : '');
            }
            if ([] !== $names && 'translations/it.yaml' === $document->path) {
                $spec['entries'] = ['field.product.title' => 'Nome', 'text.identity' => 'Identità'];
            }
            $documents[] = new Document($document->kind, $document->id, $spec, $document->path);
        }
        $manifest = new Document($fixture->manifest->kind, $fixture->manifest->id, ['version' => $version] + $fixture->manifest->spec, $fixture->manifest->path);

        return new Package($manifest, $documents, $fixture->directory);
    }

    private function upgrade(Package $package, ?Strategy $strategy = null): UpgradeReport
    {
        return self::getContainer()->get(PackageUpgrader::class)->upgrade($package, ExamplePackage::DIRECTORY, $strategy);
    }

    private function assertConflict(Package $package, string $conflict): void
    {
        try {
            $this->upgrade($package);
            self::fail(\sprintf('Conflict: %s', $conflict));
        } catch (UpgradeRefused $e) {
            self::assertTrue($e->conflicts);
            self::assertContains($conflict, array_map(strval(...), $e->reasons), implode("\n", $e->reasons));
        }
    }

    private function rename(string $sku, string $name): void
    {
        self::getContainer()->get(RecordManagerInterface::class)->update($this->products()[$sku]->id, new RecordInput('product', ['name' => $name]));
    }

    /**
     * @return array<string, RecordOutput> by SKU, sorted
     */
    private function products(string $key = 'sku', string $object = 'product'): array
    {
        $products = [];
        foreach (self::getContainer()->get(RecordFinderInterface::class)->each($object) as $record) {
            $sku = $record->values[$key] ?? null;
            self::assertIsString($sku);
            $products[$sku] = $record;
        }
        ksort($products);

        return $products;
    }
}
