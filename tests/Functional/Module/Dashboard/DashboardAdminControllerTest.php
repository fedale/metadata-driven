<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Dashboard;

use App\Module\Access\Contract\Permissions;
use App\Module\Dashboard\Application\DashboardAdministration;
use App\Tests\Support\CreatesPetObject;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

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
        self::assertSame('/d/pets', $crawler->filter('iframe')->attr('data-src'));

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
                'tiles.1.type must be one of: number, table, records.',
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
        foreach ([['GET', '/admin/dashboards'], ['GET', '/admin/dashboards/new'], ['GET', '/admin/dashboards/pets'], ['POST', '/admin/dashboards/pets/delete']] as [$method, $path]) {
            $this->client->request($method, $path);
            self::assertResponseStatusCodeSame(403, $path);
        }
    }
}
