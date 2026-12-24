<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Package;

use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Metadata\Contract\MetadataTranslationsInterface;
use App\Module\Package\Application\PackageInstaller;
use App\Module\Package\Application\Upgrade\PackageUpgrader;
use App\Module\Package\Application\Upgrade\Strategy;
use App\Module\Package\Application\Upgrade\UpgradeReport;
use App\Module\Package\Domain\Exception\UpgradeRefused;
use App\Module\Package\Domain\Repository\PackageInstallationRepository;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Schema\Contract\SchemaSynchronizerInterface;
use App\Tests\Support\ExamplePackage;
use Doctrine\ORM\EntityManagerInterface;
use Fedale\PackageFormat\Document;
use Fedale\PackageFormat\DocumentKind;
use Fedale\PackageFormat\Package;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Upgrades the example package (tests/Fixtures/packages/shop) from 1.0.0 to a 1.1.0
 * built here, against the real database.
 */
final class PackageUpgraderTest extends KernelTestCase
{
    protected function setUp(): void
    {
        self::getContainer()->get(PackageInstaller::class)->install(ExamplePackage::package(), ExamplePackage::DIRECTORY);
    }

    public function testAppliesWhatTheNewVersionChanged(): void
    {
        $report = $this->upgrade($this->newVersion([
            'objects/product.yaml' => static function (array $spec): array {
                $spec['label'] = 'Item';
                $spec['fields'] = self::withField($spec['fields'], 'acme.product.sku', ['name' => 'code']);
                $spec['fields'][] = ['id' => 'acme.product.weight', 'name' => 'weight', 'type' => 'number', 'label' => 'Weight', 'settings' => ['decimals' => 2]];

                return $spec;
            },
            'views/product.form.main.yaml' => static fn (array $spec): array => ['source' => "<fieldset><legend>{t:identity}</legend>{name} {code}</fieldset>\n"] + $spec,
            'views/product.grid.main.yaml' => null,
            'translations/it.yaml' => static fn (array $spec): array => ['entries' => ['field.product.weight' => 'Peso'] + self::map($spec['entries'])] + $spec,
        ], '2.0.0'));

        self::assertSame(['1.0.0', '2.0.0', false], [$report->from, $report->to, $report->dryRun]);
        $product = self::getContainer()->get(MetadataRegistryInterface::class)->getObject('product');
        self::assertSame('Item', $product->labelSingular);
        self::assertFalse($product->hasField('sku'));
        self::assertSame(2, $product->field('weight')->settings['decimals']);
        // Renamed, not replaced: the column and its values followed.
        $codes = array_map(static fn ($record): mixed => $record->values['code'], iterator_to_array(self::getContainer()->get(RecordFinderInterface::class)->each('product'), false));
        self::assertEqualsCanonicalizing(['OSL-01', 'BRG-02'], $codes);
        self::assertStringContainsString('{code}', (string) $product->view(ViewKind::Form)?->source);
        self::assertNull($product->view(ViewKind::Grid));
        self::assertSame('Peso', $this->italian()['field.product.weight']);
        self::assertSame('2.0.0', self::getContainer()->get(PackageInstallationRepository::class)->findByName('acme/shop')?->getVersion());
    }

    public function testAddsComputedFieldsAfterWhatTheyRead(): void
    {
        $this->upgrade($this->newVersion([
            'objects/category.yaml' => static fn (array $spec): array => ['fields' => [['id' => 'acme.category.stock', 'name' => 'stock', 'type' => 'rollup', 'label' => 'Stock', 'settings' => ['source' => 'product.family', 'function' => 'sum', 'field' => 'doubled']], ...self::map($spec['fields'])]] + $spec,
            'objects/product.yaml' => static fn (array $spec): array => ['fields' => [
                ['id' => 'acme.product.doubled', 'name' => 'doubled', 'type' => 'formula', 'label' => 'Doubled', 'settings' => ['expression' => '{pieces} * 2']],
                ['id' => 'acme.product.pieces', 'name' => 'pieces', 'type' => 'number', 'label' => 'Pieces'],
                ['id' => 'acme.product.family', 'name' => 'family', 'type' => 'relation', 'label' => 'Family', 'settings' => ['target' => 'acme.category']],
                ...self::map($spec['fields']),
            ]] + $spec,
        ]));

        $registry = self::getContainer()->get(MetadataRegistryInterface::class);
        self::assertTrue($registry->getObject('product')->hasField('doubled'));
        self::assertSame('product.family', $registry->getObject('category')->field('stock')->rollup()?->source);
    }

    /**
     * The installed version read back from the database, whose jsonb orders the keys of an
     * option its own way: {value, label} is no change of the select, even in a patch.
     */
    public function testAnUnchangedPackageChangesNothingOnceReadBack(): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $report = $this->upgrade($this->newVersion([], '1.0.1'));

        self::assertSame([], array_map(strval(...), $report->applied));
        self::assertSame([], array_map(strval(...), $report->kept));
    }

    public function testKeepsWhatOnlyTheInstanceChanged(): void
    {
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->relabelObject('product', 'Article', 'Articles');
        $metadata->createField('product', 'notes', 'text', 'Notes');

        $this->upgrade($this->newVersion(['objects/category.yaml' => static fn (array $spec): array => ['label' => 'Family'] + $spec]));

        $registry = self::getContainer()->get(MetadataRegistryInterface::class);
        self::assertSame('Family', $registry->getObject('category')->labelSingular);
        self::assertSame('Article', $registry->getObject('product')->labelSingular);
        // A field the package does not own is never touched.
        self::assertTrue($registry->getObject('product')->hasField('notes'));
    }

    /**
     * Every kind of change made here outlives any number of upgrades: a version that changes the
     * same item is a conflict, the first or the third.
     */
    public function testWhatTheInstanceChangedIsStillItsOwnAfterAnUpgrade(): void
    {
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->relabelObject('product', 'Article', 'Articles');
        $metadata->relabelField('product', 'seats', 'Places');
        $metadata->saveView('product', ViewKind::Grid, 'main', "columns:\n  - sku\n", true);
        $metadata->translate('it', 'field.product.name', 'Denominazione');
        $metadata->deleteForm('catalogue');

        self::assertSame(['objects/category.yaml: change object acme.category'], array_map(strval(...), $this->upgrade($this->newVersion(['objects/category.yaml' => self::family(...)], '1.0.1'))->applied));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame([], array_map(strval(...), $this->upgrade($this->newVersion(['objects/category.yaml' => self::family(...)], '1.0.2'))->applied));

        try {
            $this->upgrade($this->changingTheSameItems('Item', '2.0.0'));
            self::fail('What was changed here is not overwritten.');
        } catch (UpgradeRefused $e) {
            self::assertEqualsCanonicalizing([
                'objects/product.yaml: change object acme.product, changed here too',
                'objects/product.yaml: change field acme.product.seats, changed here too',
                'views/product.grid.main.yaml: change view acme.product.grid.main, changed here too',
                'translations/it.yaml: change translation it:field|acme.product|acme.product.name, changed here too',
            ], array_map(strval(...), $e->reasons));
        }

        // Kept once, not asked again until a version changes the item again.
        self::assertCount(4, $this->upgrade($this->changingTheSameItems('Item', '2.0.0'), Strategy::Keep)->kept);
        $report = $this->upgrade($this->changingTheSameItems('Item', '2.0.1'));
        self::assertSame([[], []], [array_map(strval(...), $report->applied), array_map(strval(...), $report->kept)]);
        self::assertSame('Article', $this->label('product'));
        self::assertSame('Denominazione', $this->italian()['field.product.name']);
        $this->assertRefused($this->changingTheSameItems('Good', '2.0.2'), 'objects/product.yaml: change object acme.product, changed here too');
    }

    public function testAnItemRenamedHereKeepsItsNameAndItsTranslations(): void
    {
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->renameObject('product', 'article');
        $metadata->renameField('article', 'name', 'title');

        foreach (['1.0.1', '1.0.2'] as $version) {
            $report = $this->upgrade($this->newVersion([], $version));
            self::assertSame([[], []], [array_map(strval(...), $report->applied), array_map(strval(...), $report->kept)]);
        }
        $this->upgrade($this->newVersion(['translations/it.yaml' => static fn (array $spec): array => ['entries' => ['field.product.name' => 'Titolo'] + self::map($spec['entries'])] + $spec], '1.0.3'));

        self::assertSame('Titolo', $this->italian()['field.article.title']);
    }

    public function testAnItemKeptThoughTheNewVersionRemovedItStays(): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->saveView('product', ViewKind::Grid, 'main', "columns:\n  - sku\n", true);

        $this->upgrade($this->newVersion(['views/product.grid.main.yaml' => null], '2.0.0'), Strategy::Keep);
        self::assertSame([], $this->upgrade($this->newVersion(['views/product.grid.main.yaml' => null], '2.0.1'))->applied);

        self::assertStringContainsString('sku', (string) self::getContainer()->get(MetadataRegistryInterface::class)->getObject('product')->view(ViewKind::Grid)?->source);
    }

    public function testStopsAtAConflictUnlessAStrategySaysWhoWins(): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->relabelObject('product', 'Article', 'Articles');
        $newVersion = $this->newVersion(['objects/product.yaml' => static fn (array $spec): array => ['label' => 'Item'] + $spec]);

        try {
            $this->upgrade($newVersion);
            self::fail('A conflict must stop the upgrade.');
        } catch (UpgradeRefused $e) {
            self::assertTrue($e->conflicts);
            self::assertSame(['objects/product.yaml: change object acme.product, changed here too'], array_map(strval(...), $e->reasons));
        }

        self::assertTrue($this->upgrade($newVersion, Strategy::Overwrite, dryRun: true)->dryRun);
        self::assertSame('Article', $this->label('product'));
        self::assertSame(['objects/product.yaml: change object acme.product'], array_map(strval(...), $this->upgrade($newVersion, Strategy::Keep)->kept));
        self::assertSame('Article', $this->label('product'));
    }

    public function testTheNewVersionWinsWhenAskedTo(): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->relabelObject('product', 'Article', 'Articles');

        $this->upgrade($this->newVersion(['objects/product.yaml' => static fn (array $spec): array => ['label' => 'Item'] + $spec]), Strategy::Overwrite);

        self::assertSame('Item', $this->label('product'));
    }

    public function testArchivesWhatTheNewVersionRemoved(): void
    {
        $this->upgrade($this->newVersion([
            'objects/product.yaml' => static fn (array $spec): array => ['fields' => array_values(array_filter(self::map($spec['fields']), static fn (mixed $field): bool => \is_array($field) && 'acme.product.seats' !== $field['id']))] + $spec,
            'forms/catalogue.yaml' => null,
        ], '2.0.0'));

        $registry = self::getContainer()->get(MetadataRegistryInterface::class);
        self::assertFalse($registry->getObject('product')->hasField('seats'));
        self::assertArrayHasKey('seats', $registry->getObject('product')->archivedFields);
        self::assertFalse($registry->hasForm('catalogue'));
    }

    public function testChangesWhetherAFieldIsRequiredAndUnique(): void
    {
        $newVersion = $this->newVersion(['objects/product.yaml' => static fn (array $spec): array => ['fields' => self::withField(self::withField(self::withField($spec['fields'], 'acme.product.name', ['required' => false]), 'acme.product.seats', ['required' => true]), 'acme.product.kind', ['unique' => true])] + $spec]);
        $changes = [
            'objects/product.yaml: change field acme.product.name (no longer required)',
            'objects/product.yaml: change field acme.product.kind (now unique)',
            'objects/product.yaml: change field acme.product.seats (now required)',
        ];

        self::assertSame($changes, array_map(strval(...), $this->upgrade($newVersion, dryRun: true)->applied));
        self::assertSame([true, false], $this->rules('name'));

        self::assertSame($changes, array_map(strval(...), $this->upgrade($newVersion)->applied));
        // Required where it applies: the table has no seats.
        self::assertSame([[false, false], [true, false], [false, true]], [$this->rules('name'), $this->rules('seats'), $this->rules('kind')]);
        self::assertTrue(self::getContainer()->get(SchemaSynchronizerInterface::class)->plan('product')->isEmpty());
        self::assertSame([], $this->upgrade($this->newVersion(['objects/product.yaml' => static fn (array $spec): array => ['fields' => self::withField(self::withField(self::withField($spec['fields'], 'acme.product.name', ['required' => false]), 'acme.product.seats', ['required' => true]), 'acme.product.kind', ['unique' => true])] + $spec], '1.2.0'))->applied);
    }

    public function testARuleTheRecordsDoNotFollowRefusesTheUpgrade(): void
    {
        $id = iterator_to_array(self::getContainer()->get(RecordFinderInterface::class)->each('product'), false)[0]->id;
        self::getContainer()->get(RecordManagerInterface::class)->update($id, new RecordInput('product', ['sku' => null]));
        $newVersion = $this->newVersion(['objects/product.yaml' => static fn (array $spec): array => ['label' => 'Item', 'fields' => self::withField($spec['fields'], 'acme.product.sku', ['required' => true])] + $spec]);

        $this->assertRefused($newVersion, 'objects/product.yaml: field acme.product.sku: Field "sku" cannot be required: some records have no value in it. Fill them in first.');
        // All or nothing.
        self::assertSame('Product', $this->label('product'));
        self::assertSame([false, true], $this->rules('sku'));
    }

    public function testAMigrationStepFillsAFieldBeforeItIsRequired(): void
    {
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        // The first version gives a note no one fills in, and a form that does not ask for it.
        $this->upgrade($this->newVersion(['objects/product.yaml' => self::withNote(...)]));
        $metadata->saveForm('own', "label: Own\nobject: product\nfields: [name]\n");
        $package = $this->newVersion(['objects/product.yaml' => static function (array $spec): array {
            $spec = self::withNote($spec);

            return ['fields' => self::withField($spec['fields'], 'acme.product.note', ['required' => true, 'unique' => true])] + $spec;
        }], '2.0.0');
        $manifest = new Document($package->manifest->kind, $package->manifest->id, ['migrations' => ['2.0.0' => [['op' => 'copy_values', 'from' => 'acme.product.name', 'to' => 'acme.product.note']]]] + $package->manifest->spec, $package->manifest->path);
        $newVersion = new Package($manifest, $package->documents, $package->directory);

        $this->assertRefused($newVersion, 'objects/product.yaml: field acme.product.note: Field "note" cannot be required, these forms do not ask for it: "own", (root). List it in their "fields" first.');
        $metadata->deleteForm('own');
        $this->upgrade($newVersion);
        self::assertSame([true, true], $this->rules('note'));
    }

    public function testARuleChangedHereTooIsAConflict(): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->relabelField('product', 'seats', 'Places');
        $newVersion = $this->newVersion(['objects/product.yaml' => static fn (array $spec): array => ['fields' => self::withField($spec['fields'], 'acme.product.seats', ['required' => true])] + $spec]);

        $this->assertRefused($newVersion, 'objects/product.yaml: change field acme.product.seats (now required), changed here too');
        $this->upgrade($newVersion, Strategy::Keep);
        self::assertSame([false, false], $this->rules('seats'));
    }

    public function testRefusesWhatItCannotUpgrade(): void
    {
        $this->assertRefused(
            $this->newVersion(['objects/product.yaml' => static fn (array $spec): array => ['fields' => self::withField($spec['fields'], 'acme.product.seats', ['type' => 'text', 'settings' => []])] + $spec]),
            'objects/product.yaml: field acme.product.seats: its type changed from number to text, which an upgrade cannot do yet: change it by hand first.',
        );
        $this->assertRefused($this->newVersion([], '1.0.0'), 'acme/shop 1.0.0 is installed: 1.0.0 is not newer.');
        self::getContainer()->get(MetadataManagerInterface::class)->createObject('tag_group', 'Tag group', 'Tag groups');
        $this->assertRefused(
            $this->newVersion(['objects/tag.yaml' => static fn (array $spec): array => ['name' => 'tag_group'] + $spec], '2.0.0'),
            'objects/tag.yaml: object acme.tag: this instance already has an object "tag_group".',
        );
    }

    /**
     * A field added here, then by the new version under the same name: the upgrade stops before
     * changing anything, naming the field in the way, and goes through once it is renamed.
     */
    public function testRefusesANewFieldNamedLikeOneAddedHere(): void
    {
        $manager = self::getContainer()->get(MetadataManagerInterface::class);
        $manager->createField('product', 'weight', 'text', 'Weight (ours)');
        $newVersion = $this->newVersion([
            'objects/product.yaml' => static function (array $spec): array {
                $spec['fields'] = [...self::map($spec['fields']), ['id' => 'acme.product.weight', 'name' => 'weight', 'type' => 'number', 'label' => 'Weight']];

                return $spec;
            },
        ]);

        $reason = 'objects/product.yaml: field acme.product.weight: object "product" already has a field "weight" of this instance: rename it first.';
        self::assertContains($reason, array_map(strval(...), self::getContainer()->get(PackageUpgrader::class)->preview($newVersion)->refusals), 'The admin\'s preview shows it.');
        $this->assertRefused($newVersion, $reason);
        self::assertSame('Weight (ours)', self::getContainer()->get(MetadataRegistryInterface::class)->getObject('product')->field('weight')->label);

        $manager->renameField('product', 'weight', 'weight_note');
        $this->upgrade($newVersion);
        $product = self::getContainer()->get(MetadataRegistryInterface::class)->getObject('product');
        self::assertSame('number', $product->field('weight')->type);
        self::assertSame('Weight (ours)', $product->field('weight_note')->label);
    }

    public function testTheVersionNumberMustFitTheChanges(): void
    {
        $this->assertRefused(
            $this->newVersion(['forms/catalogue.yaml' => null], '1.1.0'),
            'forms/catalogue.yaml: form acme.catalogue: a removal needs a new major version, 1.1.0 is not one.',
        );
        $this->assertRefused(
            $this->newVersion(['objects/tag.yaml' => static fn (array $spec): array => ['fields' => [...self::map($spec['fields']), ['id' => 'acme.tag.colour', 'name' => 'colour', 'type' => 'text', 'label' => 'Colour']]] + $spec], '1.0.1'),
            'objects/tag.yaml: field acme.tag.colour: an addition needs a new minor version, 1.0.1 is not one.',
        );
        // A label is a patch.
        $this->upgrade($this->newVersion(['objects/tag.yaml' => static fn (array $spec): array => ['label' => 'Label'] + $spec], '1.0.1'));
        self::assertSame('Label', $this->label('tag'));
    }

    public function testRunsTheMigrationStepsOfTheNewVersion(): void
    {
        $package = $this->newVersion([
            'objects/product.yaml' => static fn (array $spec): array => ['fields' => [...self::map($spec['fields']), ['id' => 'acme.product.reference', 'name' => 'reference', 'type' => 'text', 'label' => 'Reference']]] + $spec,
        ], '2.0.0');
        $manifest = new Document($package->manifest->kind, $package->manifest->id, ['migrations' => [
            '2.0.0' => [['op' => 'copy_values', 'from' => 'acme.product.sku', 'to' => 'acme.product.reference']],
            // Already installed: not run again.
            '1.0.0' => [['op' => 'copy_values', 'from' => 'acme.product.name', 'to' => 'acme.product.reference']],
        ]] + $package->manifest->spec, $package->manifest->path);

        $report = $this->upgrade(new Package($manifest, $package->documents, $package->directory));

        self::assertContains('package.yaml: migration 2.0.0: copy_values acme.product.sku to acme.product.reference', array_map(strval(...), $report->applied));
        foreach (self::getContainer()->get(RecordFinderInterface::class)->each('product') as $record) {
            self::assertSame($record->values['sku'], $record->values['reference']);
        }
    }

    public function testUpgradesFromTheConsole(): void
    {
        $command = new CommandTester((new Application(self::bootKernel()))->find('metadata:package:upgrade'));

        // The example itself is 1.0.0, installed: not newer.
        self::assertSame(1, $command->execute(['package' => ExamplePackage::DIRECTORY]));
        self::assertStringContainsString('acme/shop 1.0.0 is installed: 1.0.0 is not newer.', $command->getDisplay());
        self::assertSame(1, $command->execute(['package' => ExamplePackage::DIRECTORY, '--strategy' => 'mine']));
        self::assertStringContainsString('--strategy is keep or overwrite.', $command->getDisplay());
    }

    private function changingTheSameItems(string $label, string $version): Package
    {
        return $this->newVersion([
            'objects/category.yaml' => self::family(...),
            'objects/product.yaml' => static fn (array $spec): array => ['label' => $label, 'fields' => self::withField($spec['fields'], 'acme.product.seats', ['label' => 'Chairs'])] + $spec,
            'views/product.grid.main.yaml' => static fn (array $spec): array => ['source' => "columns:\n  - name\n"] + $spec,
            'translations/it.yaml' => static fn (array $spec): array => ['entries' => ['field.product.name' => 'Titolo'] + self::map($spec['entries'])] + $spec,
            'forms/catalogue.yaml' => null,
        ], $version);
    }

    /**
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    private static function family(array $spec): array
    {
        return ['label' => 'Family'] + $spec;
    }

    /**
     * The example package as a new version: its seeds left out (upgrading them is the next
     * step of phase 4), some documents changed (a closure) or removed (null).
     *
     * @param array<string, (\Closure(array<string, mixed>): array<string, mixed>)|null> $changes
     */
    private function newVersion(array $changes, string $version = '1.1.0'): Package
    {
        $fixture = ExamplePackage::package();
        $documents = [];
        foreach ($fixture->documents as $document) {
            if (DocumentKind::Seed === $document->kind || (\array_key_exists($document->path, $changes) && null === $changes[$document->path])) {
                continue;
            }
            $change = $changes[$document->path] ?? null;
            $documents[] = null === $change ? $document : new Document($document->kind, $document->id, $change($document->spec), $document->path);
        }
        $manifest = new Document($fixture->manifest->kind, $fixture->manifest->id, ['version' => $version] + $fixture->manifest->spec, $fixture->manifest->path);

        return new Package($manifest, $documents, $fixture->directory);
    }

    private function upgrade(Package $package, ?Strategy $strategy = null, bool $dryRun = false): UpgradeReport
    {
        return self::getContainer()->get(PackageUpgrader::class)->upgrade($package, ExamplePackage::DIRECTORY, $strategy, $dryRun);
    }

    private function assertRefused(Package $package, string $reason): void
    {
        try {
            $this->upgrade($package);
            self::fail(\sprintf('Refused: %s', $reason));
        } catch (UpgradeRefused $e) {
            self::assertContains($reason, array_map(strval(...), $e->reasons), implode("\n", $e->reasons));
        }
    }

    /**
     * @param array<string, mixed> $spec
     *
     * @return array<string, mixed>
     */
    private static function withNote(array $spec): array
    {
        return ['fields' => [...self::map($spec['fields']), ['id' => 'acme.product.note', 'name' => 'note', 'type' => 'text', 'label' => 'Note']]] + $spec;
    }

    /**
     * @return array{bool, bool} whether a field of the products is required, and unique
     */
    private function rules(string $field): array
    {
        $definition = self::getContainer()->get(MetadataRegistryInterface::class)->getObject('product')->field($field);

        return [$definition->isRequired, $definition->isUnique];
    }

    private function label(string $object): string
    {
        return self::getContainer()->get(MetadataRegistryInterface::class)->getObject($object)->labelSingular;
    }

    /**
     * @return array<string, string|null>
     */
    private function italian(): array
    {
        $entries = [];
        foreach (self::getContainer()->get(MetadataTranslationsInterface::class)->entries('it') as $entry) {
            $entries[$entry->key] = $entry->translation;
        }

        return $entries;
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array<mixed>
     */
    private static function withField(mixed $fields, string $id, array $changes): array
    {
        return array_map(static fn (mixed $field): mixed => \is_array($field) && $id === $field['id'] ? $changes + $field : $field, self::map($fields));
    }

    /**
     * @return array<mixed>
     */
    private static function map(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }
}
