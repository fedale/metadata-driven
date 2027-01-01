<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Admin;

use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Tests\Support\CreatesPetObject;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The visual editor of a grid view: what the page gives it to offer, and the preview it asks for.
 */
final class GridViewEditorTest extends WebTestCase
{
    use CreatesPetObject;
    use SignsIn;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::signInAsSuperAdmin($this->client);
        self::createPetObject(self::getContainer());
        $this->manager()->createField('pet', 'secret', 'password', 'Secret');
        $this->manager()->createField('pet', 'labels', 'tags', 'Labels');
    }

    public function testANewViewStartsWithEveryFieldThatCanBeShown(): void
    {
        $crawler = $this->client->request('GET', '/admin/objects/pet/views/new/grid');
        self::assertResponseIsSuccessful();
        $source = $crawler->filter('textarea[name="view[source]"]')->text(null, false);
        self::assertStringStartsWith("columns:\n  - name\n  - ", $source);
        self::assertStringContainsString('- labels', $source);
        self::assertStringNotContainsString('secret', $source);
        self::assertStringNotContainsString('active', $source);

        // It can be saved as it is.
        $this->client->submitForm('Save', ['view[name]' => 'list', 'view[source]' => $source]);
        self::assertResponseRedirects('/admin/objects/pet/views', 303);
        self::assertNotNull(self::getContainer()->get(MetadataRegistryInterface::class)->getObject('pet')->view(ViewKind::Grid, 'list'));
    }

    public function testThePageTellsTheEditorWhatThereIsToChoose(): void
    {
        $crawler = $this->client->request('GET', '/admin/objects/pet/views/new/grid');
        $editor = $crawler->filter('[data-controller~="grid-view-editor"]');
        self::assertSame('/admin/objects/pet/grid-preview', $editor->attr('data-grid-view-editor-preview-value'));
        self::assertSelectorExists('button[data-action="form-editor#showVisual grid-view-editor#open"]');

        /** @var array{fields: array<string, array{label: string, sortable: bool, joinable: bool, lanes: bool, numeric: bool, unit: bool, choices: list<array{value: string, label: string}>}>, renderers: array<string, array{label: string, options: list<array<string, mixed>>}>, gridOptions: list<array{name: string, label: string, options: list<array{name: string, kind: string, choices: list<array{value: mixed, label: string}>, min: int|null, max: int|null}>}>, sortColumns: list<string>} $catalogue */
        $catalogue = json_decode((string) $editor->attr('data-grid-view-editor-catalogue-value'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('secret', $catalogue['fields']);
        self::assertSame('Name', $catalogue['fields']['name']['label']);
        self::assertTrue($catalogue['fields']['name']['joinable']);
        self::assertFalse($catalogue['fields']['labels']['sortable']);
        self::assertFalse($catalogue['fields']['labels']['joinable']);
        self::assertContains(['value' => 'dog', 'label' => 'Dog'], $catalogue['fields']['species']['choices']);
        self::assertSame(['species'], array_keys(array_filter($catalogue['fields'], static fn (array $field): bool => $field['lanes'])));
        self::assertSame(['weight', 'age'], array_keys(array_filter($catalogue['fields'], static fn (array $field): bool => $field['numeric'])));
        self::assertSame(['species'], array_keys(array_filter($catalogue['fields'], static fn (array $field): bool => $field['unit'])));
        self::assertSame(['badge', 'date', 'truncate'], array_keys($catalogue['renderers']));
        self::assertSame('Badge', $catalogue['renderers']['badge']['label']);
        self::assertSame('by_value', $catalogue['renderers']['badge']['options'][0]['kind']);
        self::assertSame(['Characters shown', 1000, 80], [$catalogue['renderers']['truncate']['options'][0]['label'], $catalogue['renderers']['truncate']['options'][0]['max'], $catalogue['renderers']['truncate']['options'][0]['default']]);
        self::assertSame(['created_at', 'updated_at'], $catalogue['sortColumns']);
        self::assertSame(['Rows and pages', 'Appearance', 'Filters', 'Toolbar'], array_column($catalogue['gridOptions'], 'label'));
        $options = array_column(array_merge(...array_column($catalogue['gridOptions'], 'options')), null, 'name');
        self::assertArrayNotHasKey('page_size', $options);
        self::assertSame(['choice', [['value' => true, 'label' => 'Yes'], ['value' => false, 'label' => 'No']]], [$options['show_export']['kind'], $options['show_export']['choices']]);
        self::assertSame(['integer', 2, 1000], [$options['page_select_from']['kind'], $options['page_select_from']['min'], $options['page_select_from']['max']]);
        self::assertSame(['numbers', 'names', 'texts'], [$options['page_sizes']['kind'], $options['renderers']['kind'], $options['caption']['kind']]);
        self::assertSame(['en', 'it', 'fr', 'es', 'de'], array_column($options['caption']['choices'], 'value'));
        // A text the editor would show as its key.
        self::assertStringNotContainsString('admin.view.', (string) $editor->attr('data-grid-view-editor-texts-value'));

        // A form view has its own.
        $this->client->request('GET', '/admin/objects/pet/views/new/form');
        self::assertSelectorNotExists('[data-controller~="grid-view-editor"]');
    }

    public function testPreviewsTheFirstRecordsWithoutSaving(): void
    {
        $this->records(7);
        $this->preview(<<<'YAML'
            columns:
              - { name: both, label: Both, template: '{name} #{chip_code}' }
              - { field: species, renderer: badge, options: { tones: { dog: success } } }
              - { field: weight, hidden: true }
            sort: { both: desc }
            page_size: 50
            board: { group_by: species, default: true }
            YAML);
        self::assertResponseIsSuccessful();
        $crawler = $this->client->getCrawler();
        self::assertSame(['Both', 'Species'], $crawler->filter('th')->each(static fn ($th): string => trim($th->text())));
        self::assertSame(['Pet 7 #C7', 'Pet 6 #C6', 'Pet 5 #C5', 'Pet 4 #C4', 'Pet 3 #C3'], $crawler->filter('td[data-col-key="both"]')->each(static fn ($td): string => trim($td->text())));
        self::assertSelectorExists('td .gv-badge--tone-success');
        // It goes inside the form of the view.
        self::assertSelectorNotExists('form');
        self::assertNull(self::getContainer()->get(MetadataRegistryInterface::class)->getObject('pet')->view(ViewKind::Grid));

        // Every problem at once, as on save.
        $this->preview("columns: [secret, nickname]\npage_size: 0");
        self::assertResponseStatusCodeSame(422);
        self::assertCount(3, $this->client->getCrawler()->filter('.md-visual__problems li'));
        self::assertAnySelectorTextContains('li', '"secret" is write-only');
        $this->preview('columns: [');
        self::assertResponseStatusCodeSame(422);

        $this->client->request('POST', '/admin/objects/nothing/grid-preview');
        self::assertResponseStatusCodeSame(404);
    }

    public function testAnObjectWithoutRecordsSaysSo(): void
    {
        $this->preview('columns: [name]');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('td', 'No record yet.');
        $this->preview('columns: [{ field: name, hidden: true }]');
        self::assertSelectorTextContains('p', 'No visible column.');
    }

    public function testThePreviewIsForAdministratorsOnly(): void
    {
        self::signIn($this->client, 'member@example.com');
        $this->preview('columns: [name]');
        self::assertResponseStatusCodeSame(403);
    }

    public function testShowsOnlyWhatItsReaderMayRead(): void
    {
        $this->records(1);
        $this->manager()->restrictField('pet', 'chip_code', FieldRestriction::Read);

        self::signIn($this->client, 'builder@example.com', [Permissions::ADMINISTER]);
        $this->preview('columns: [name]');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('table');
        self::assertSelectorTextContains('p', 'your roles do not let you read these records');

        self::signIn($this->client, 'reader@example.com', [Permissions::ADMINISTER, Permissions::record('pet', RecordAction::Read)]);
        $this->preview("columns: [name, chip_code, { name: both, template: '{name} {chip_code}' }]\nsort: { chip_code: asc }");
        self::assertResponseIsSuccessful();
        self::assertSame(['Name'], $this->client->getCrawler()->filter('th')->each(static fn ($th): string => trim($th->text())));
        self::assertStringNotContainsString('C1', (string) $this->client->getResponse()->getContent());
    }

    private function preview(string $definition): void
    {
        $this->client->request('POST', '/admin/objects/pet/grid-preview', ['definition' => $definition]);
    }

    private function records(int $count): void
    {
        $records = self::getContainer()->get(RecordManagerInterface::class);
        for ($i = 1; $i <= $count; ++$i) {
            $records->create(new RecordInput('pet', ['name' => 'Pet '.$i, 'chip_code' => 'C'.$i, 'species' => 'dog']));
        }
    }

    private function manager(): MetadataManagerInterface
    {
        return self::getContainer()->get(MetadataManagerInterface::class);
    }
}
