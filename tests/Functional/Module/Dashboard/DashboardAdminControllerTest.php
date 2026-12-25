<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Dashboard;

use App\Module\Access\Contract\Permissions;
use App\Module\Dashboard\Application\DashboardAdministration;
use App\Tests\Support\CreatesPetObject;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Dashboards written and checked from the admin UI.
 */
final class DashboardAdminControllerTest extends WebTestCase
{
    use CreatesPetObject;
    use SignsIn;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::createPetObject(self::getContainer());
    }

    public function testWritesChangesAndDeletesADashboard(): void
    {
        self::signInAsSuperAdmin($this->client);
        $crawler = $this->client->request('GET', '/admin/dashboards');
        self::assertSelectorTextContains('.md-side-nav__item--current', 'Dashboards');
        $this->client->click($crawler->selectLink('Add dashboard')->link());
        self::assertAnySelectorTextContains('.md-form-object__fields', 'born_on: date');
        self::assertSelectorNotExists('iframe');

        $this->client->submitForm('Save', ['dashboard[name]' => 'pets', 'dashboard[definition]' => "label: Pets\ntiles: [{ type: number, label: Pets, object: pet }]"]);
        self::assertResponseRedirects('/admin/dashboards/pets', 303);
        $crawler = $this->client->followRedirect();
        self::assertSame('/d/pets', $crawler->filter('.md-form-editor__open')->attr('href'));

        $this->client->submitForm('Save', ['dashboard[definition]' => "label: All the pets\nroles: [ROLE_SUPER_ADMIN]\ntiles: [{ type: number, label: Pets, object: pet }]"]);
        self::assertResponseRedirects('/admin/dashboards/pets', 303);
        $this->client->request('GET', '/admin/dashboards');
        self::assertSelectorTextContains('table', 'All the pets');
        self::assertSelectorTextContains('table', 'ROLE_SUPER_ADMIN');

        $this->client->request('GET', '/admin/dashboards/pets');
        $this->client->submitForm('Delete dashboard');
        self::assertResponseRedirects('/admin/dashboards', 303);
        self::assertNull(self::getContainer()->get(DashboardAdministration::class)->find('pets'));
    }

    public function testShowsEveryErrorOfADefinition(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/admin/dashboards/new');
        foreach ([
            ['label: [', ['The YAML can\'t be read']],
            ['just a text', ['A dashboard is written as keys and values']],
            ["label: Pets\nrefresh: 7\ntiles: []", ['refresh must be one of: 1, 5, 10, 15, 30, 60.']],
            ["label: Pets\nrefresh: '5'\ntiles: []", ['refresh must be one of: 1, 5, 10, 15, 30, 60.']],
            ["title: Pets\nroles: []\ntiles: []", ['title: there is no such key here', 'label must be a text', 'roles must be a list of 1 to', '"tiles" must be a list of 1 to 24 tiles.']],
            [<<<'YAML'
                label: Pets
                tiles:
                  - { type: gauge, label: Gauge, object: pet }
                  - { type: number, label: Wide, object: pet, width: 13, group_by: species }
                  - { type: number, label: Median, object: pet, value: median.age }
                  - { type: table, label: Sorted, object: pet, group_by: species, sort: sum.age, period: decade }
                  - { type: number, label: Filtered, object: pet, filters: [{ field: age, operator: like, value: 1 }, { field: age }, { field: age, operator: empty, value: 1 }] }
                YAML, [
                'tiles.1.type must be one of: number, table, records, bar, line, pie.',
                'tiles.2.width must be a whole number from 1 to 12.',
                'tiles.2.group_by: there is no such key here',
                'tiles.3.value: "median.age" is no value to show',
                'tiles.4.sort must be one of: group, count.',
                'tiles.4.period must be one of: day, week, month, quarter, year.',
                'tiles.5.filters.1.operator must be one of: eq',
                'tiles.5.filters.2.value: the operator "eq" needs a value',
                'tiles.5.filters.3.value: the operator "empty" takes no value.',
            ]],
            [<<<'YAML'
                label: Pets
                roles: [ROLE_NOBODY]
                tiles:
                  - { type: number, label: Cars, object: car }
                  - { type: table, label: By colour, object: pet, group_by: colour }
                  - { type: number, label: Names, object: pet, value: sum.name }
                  - { type: table, label: By species, object: pet, group_by: species, period: month }
                  - { type: number, label: Old, object: pet, filters: [{ field: age, operator: gt, value: old }] }
                  - { type: number, label: Mine, object: pet, filters: [{ field: owner_email, value: $ME }] }
                YAML, [
                'there is no role "ROLE_NOBODY"',
                'tiles.1: there is no object "car".',
                'tiles.2: "pet" has no field "colour".',
                'tiles.3: "name" has no sum',
                'tiles.4: "species" is no date',
                'tiles.5: "old" is no number',
                'tiles.6: there is no variable "$ME"; the variables are ',
            ]],
            [<<<'YAML'
                label: Pets
                filters:
                  - { name: born, type: period, label: Born, fields: { pet: born_on }, default: tomorrow }
                  - { name: born, type: choice, label: Species, fields: { pet: species }, object: pet }
                  - { name: born_to, type: choice, label: Species, fields: species }
                  - { name: group, type: slider, label: Age, fields: { pet: age } }
                tiles:
                  - { type: pie, label: Average, object: pet, group_by: species, value: avg.age, limit: 9 }
                  - { type: line, label: Sorted, object: pet, group_by: born_on, sort: count }
                YAML, [
                'filters.1.default must be one of: today, ',
                'filters.2.name: "born" can\'t be the name of a filter',
                'filters.2.object: there is no such key here',
                'filters.3.name: "born_to" can\'t be the name of a filter',
                'filters.3.fields must say on which field of each object',
                'filters.4.type must be one of: period, record, choice.',
                'tiles.1.value: the slices of a pie add up to a whole',
                'tiles.1.limit must be a whole number from 1 to 8.',
                'tiles.2.sort: there is no such key here',
            ]],
            [<<<'YAML'
                label: Pets
                filters:
                  - { name: born, type: period, label: Born, fields: { pet: name, car: made_on } }
                  - { name: owner, type: record, object: pet, label: Owner, fields: { pet: species } }
                  - { name: name, type: choice, label: Name, fields: { pet: name } }
                tiles: [{ type: number, label: Pets, object: pet }]
                YAML, ['filters.3.name: "name" can\'t be the name of a filter']],
            [<<<'YAML'
                label: Pets
                filters:
                  - { name: born, type: period, label: Born, fields: { pet: name, car: made_on } }
                  - { name: owner, type: record, object: pet, label: Owner, fields: { pet: species } }
                  - { name: named, type: choice, label: Name, fields: { pet: name } }
                  - { name: species, type: choice, label: Species, fields: { pet: species }, default: dragon }
                tiles:
                  - { type: line, label: Along names, object: pet, group_by: species }
                  - { type: bar, label: Dates, object: pet, group_by: species, value: max.born_on }
                  - { type: bar, label: Through, object: pet, group_by: species.name }
                  - { type: bar, label: Through none, object: pet, group_by: owner.name }
                YAML, [
                'filters.1.fields: "name" is no date.',
                'filters.1.fields: there is no object "car".',
                'filters.2.fields: "species" is no relation with "pet".',
                'filters.3.fields: "name" is no select, status or yes/no.',
                'filters.4.default must be one of: ',
                'tiles.1: "species" is no date: a line goes along the periods of one.',
                'tiles.2: "born_on" is a date: a chart draws numbers.',
                'tiles.3: "species" of "pet" is no relation',
                'tiles.4: "pet" has no field "owner".',
            ]],
        ] as [$definition, $errors]) {
            $this->client->submitForm('Save', ['dashboard[name]' => 'pets', 'dashboard[definition]' => $definition]);
            self::assertResponseStatusCodeSame(422);
            foreach ($errors as $error) {
                self::assertAnySelectorTextContains('.gv-form-error', $error);
            }
        }

        foreach (['Pets', 'new', str_repeat('a', 64)] as $name) {
            $this->client->submitForm('Save', ['dashboard[name]' => $name, 'dashboard[definition]' => "label: Pets\ntiles: [{ type: number, label: Pets, object: pet }]"]);
            self::assertResponseStatusCodeSame(422, $name);
        }
        self::assertSame([], self::getContainer()->get(DashboardAdministration::class)->all());
    }

    public function testTheVisualEditorHasWhatToChooseFrom(): void
    {
        self::signInAsSuperAdmin($this->client);
        $crawler = $this->client->request('GET', '/admin/dashboards/new');
        $editor = $crawler->filter('[data-controller~="dashboard-editor"]');
        self::assertSame('/admin/dashboards/new/preview', $editor->attr('data-dashboard-editor-preview-value'));
        self::assertSame("label: ''\ntiles: []\n", $crawler->filter('textarea[name="dashboard[definition]"]')->text(normalizeWhitespace: false));
        self::assertSelectorExists('[data-form-editor-target="visualPanel"] [data-dashboard-editor-target="canvas"]');

        /** @var array{objects: array<string, array{fields: array<string, array<string, mixed>>}>, types: array<string, array{keys: list<string>}>, variables: list<string>, refreshes: list<int>} $catalogue */
        $catalogue = json_decode((string) $editor->attr('data-dashboard-editor-catalogue-value'), true, flags: \JSON_THROW_ON_ERROR);
        $fields = $catalogue['objects']['pet']['fields'];
        self::assertTrue($fields['born_on']['date']);
        self::assertTrue($fields['age']['number']);
        self::assertFalse($fields['name']['number']);
        self::assertTrue($fields['species']['groupable']);
        self::assertNotSame([], $fields['species']['choices']);
        self::assertSame(['value'], $catalogue['types']['number']['keys']);
        self::assertContains('$TODAY', $catalogue['variables']);
        self::assertSame([1, 5, 10, 15, 30, 60], $catalogue['refreshes']);

        // Every text the editor shows is translated, in both languages.
        foreach (['en', 'it'] as $locale) {
            $crawler = $this->client->request('GET', '/admin/dashboards/new', server: ['HTTP_ACCEPT_LANGUAGE' => $locale]);
            $texts = json_decode((string) $crawler->filter('[data-controller~="dashboard-editor"]')->attr('data-dashboard-editor-texts-value'), true, flags: \JSON_THROW_ON_ERROR);
            self::assertIsArray($texts);
            self::assertSame([], array_filter($texts, static fn (mixed $text): bool => !\is_string($text) || 1 === preg_match('/^(admin|dashboard|rule)\./', $text)));
        }
    }

    public function testPreviewsATileNotSaved(): void
    {
        self::signInAsSuperAdmin($this->client);
        $crawler = $this->preview('{ type: number, label: Pets, object: pet }');
        self::assertResponseIsSuccessful();
        self::assertSame('0', trim($crawler->filter('.md-dashboard__number')->text()));
        self::assertCount(0, $crawler->filter('a'));
        self::assertCount(0, $crawler->filter('turbo-frame'));
        $this->preview('{ type: bar, label: Pets, object: pet, group_by: species }');
        self::assertResponseIsSuccessful();

        // What is wrong, without the place of a tile that is alone.
        $crawler = $this->preview('{ type: table, label: Pets, object: pet, group_by: colour, width: 13 }');
        self::assertResponseStatusCodeSame(422);
        self::assertSame('width must be a whole number from 1 to 12.', $crawler->filter('.md-visual__problems li')->text());
        $crawler = $this->preview('{ type: table, label: Pets, object: pet, group_by: colour }');
        self::assertResponseStatusCodeSame(422);
        self::assertSame('"pet" has no field "colour".', $crawler->filter('.md-visual__problems li')->text());
        $this->client->request('POST', '/admin/dashboards/new/preview');
        self::assertResponseStatusCodeSame(422);
        self::assertSame([], self::getContainer()->get(DashboardAdministration::class)->all());
    }

    public function testThePreviewHasTheRightsOfWhoWrites(): void
    {
        self::signIn($this->client, 'model@example.com', [Permissions::ADMINISTER]);
        $this->preview('{ type: number, label: Pets, object: pet }');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.md-dashboard__number');
        self::assertSelectorTextContains('body', 'Not available to you.');
    }

    private function preview(string $tile): Crawler
    {
        return $this->client->request('POST', '/admin/dashboards/new/preview', ['definition' => "label: x\ntiles: [".$tile.']']);
    }

    public function testANameIsTakenOnce(): void
    {
        self::signInAsSuperAdmin($this->client);
        self::getContainer()->get(DashboardAdministration::class)->create('pets', "label: Pets\ntiles: [{ type: number, label: Pets, object: pet }]");
        $this->client->request('GET', '/admin/dashboards/new');
        $this->client->submitForm('Save', ['dashboard[name]' => 'pets', 'dashboard[definition]' => "label: Others\ntiles: [{ type: number, label: Pets, object: pet }]"]);
        self::assertAnySelectorTextContains('.gv-form-error', 'A dashboard named "pets" already exists.');
    }

    public function testOnlyForWhoManagesTheModel(): void
    {
        self::getContainer()->get(DashboardAdministration::class)->create('pets', "label: Pets\ntiles: [{ type: number, label: Pets, object: pet }]");
        self::signIn($this->client, 'members@example.com', [Permissions::MEMBERS]);
        foreach ([['GET', '/admin/dashboards'], ['GET', '/admin/dashboards/new'], ['GET', '/admin/dashboards/pets'], ['POST', '/admin/dashboards/pets/delete'], ['POST', '/admin/dashboards/new/preview']] as [$method, $path]) {
            $this->client->request($method, $path);
            self::assertResponseStatusCodeSame(403, $path);
        }
    }
}
