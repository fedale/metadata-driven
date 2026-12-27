<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Dashboard;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\Policy\RecordPolicy;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Dashboard\Application\DashboardAdministration;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Rule\Contract\RuleJson;
use App\Tests\Support\CreatesWorkspaces;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A dashboard as its readers open it: who sees it, what each tile shows, with whose rights.
 */
final class DashboardControllerTest extends WebTestCase
{
    use CreatesWorkspaces;
    use SignsIn;

    private const string SALES = <<<'YAML'
        label: Sales
        description: The deals of the year
        roles: [ROLE_SALES]
        tiles:
          - { type: number, label: Deals, object: deal }
          - { type: number, label: Won, object: deal, value: sum.amount, filters: [{ field: stage, value: won }] }
          - { type: table, label: By stage, object: deal, group_by: stage, values: [count, sum.amount, avg.amount] }
          - { type: table, label: By month, object: deal, group_by: closed_on, limit: 1 }
          - { type: table, label: By customer, object: deal, group_by: customer, sort: group }
          - { type: records, label: Largest, object: deal, fields: [name, amount, customer], sort: -amount, limit: 2, width: 12 }
          - { type: number, label: Closing from today, object: deal, filters: [{ field: closed_on, operator: gte, value: $TODAY }] }
        YAML;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $container = self::getContainer();
        $metadata = $container->get(MetadataManagerInterface::class);
        $metadata->createObject('customer', 'Customer', 'Customers');
        $metadata->createField('customer', 'name', 'text', 'Name');
        $metadata->createObject('deal', 'Deal', 'Deals');
        $metadata->createField('deal', 'name', 'text', 'Name');
        $metadata->createField('deal', 'stage', 'select', 'Stage', settings: ['options' => [['value' => 'open', 'label' => 'In progress'], ['value' => 'won', 'label' => 'Closed, won']]]);
        $metadata->createField('deal', 'amount', 'number', 'Amount', settings: ['decimals' => 2]);
        $metadata->createField('deal', 'closed_on', 'date', 'Closed on');
        $metadata->createField('deal', 'customer', 'relation', 'Customer', settings: ['target' => 'customer']);
        $records = $container->get(RecordManagerInterface::class);
        $acme = $records->create(new RecordInput('customer', ['name' => 'Acme']))->id;
        foreach ([
            ['Chairs', 'won', '1200.50', '2026-02-03', $acme],
            ['Tables', 'won', '99.50', '2026-03-10', null],
            ['Lamps <b>', 'open', '3000', '2026-03-12', $acme],
            ['Rugs', null, null, null, null],
        ] as [$name, $stage, $amount, $closed, $customer]) {
            $records->create(new RecordInput('deal', ['name' => $name, 'stage' => $stage, 'amount' => $amount, 'closed_on' => $closed, 'customer' => $customer]));
        }
        $container->get(PermissionSynchronizer::class)->syncAll();
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_SALES', null, [
            Permissions::record('deal', RecordAction::Read),
            Permissions::record('customer', RecordAction::Read),
        ]);
        $container->get(DashboardAdministration::class)->create('sales', self::SALES);
    }

    public function testARefreshReadsTheTilesOfAnOpenPageAgain(): void
    {
        self::signInAsSuperAdmin($this->client);
        $crawler = $this->client->request('GET', '/d/sales');
        self::assertCount(0, $crawler->filter('[data-controller~="dashboard-refresh"]'));

        $definition = "label: Live\nrefresh: 5\ntiles:\n  - { type: number, label: Deals, object: deal }\n  - { type: number, label: All, object: deal }";
        self::getContainer()->get(DashboardAdministration::class)->create('live', $definition);
        foreach (['en' => 'Refreshes by itself every 5 minutes', 'it' => 'Si aggiorna da sola ogni 5 minuti'] as $locale => $text) {
            $crawler = $this->client->request('GET', '/d/live', server: ['HTTP_ACCEPT_LANGUAGE' => $locale]);
            $refresh = $crawler->filter('[data-controller~="dashboard-refresh"]');
            self::assertSame('5', $refresh->attr('data-dashboard-refresh-minutes-value'));
            self::assertCount(2, $refresh->filter('turbo-frame[data-dashboard-refresh-target="tile"]'));
            self::assertStringContainsString($text, $refresh->text());
        }
    }

    public function testThePageHoldsAFrameForEachTile(): void
    {
        self::signIn($this->client, 'seller@example.com', ['ROLE_SALES']);
        $this->client->request('GET', '/dashboards');
        self::assertSelectorTextContains('.md-tiles', 'The deals of the year');
        self::assertSelectorNotExists('a[href="/admin/dashboards/new"]');

        $this->client->clickLink('Sales');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Sales');
        self::assertSelectorCount(7, '.md-dashboard turbo-frame[loading="lazy"]');
        self::assertSelectorExists('#tile-2[src="/d/sales/tiles/2"]');
        self::assertSelectorExists('.md-dashboard__tile--records[style="--span: 12"]');
        self::assertSelectorTextContains('.md-side-nav__child--current', 'Sales');
        // The counts of the Records pages' sidebar are here too: objects, forms, views, dashboards.
        self::assertSame(['2', '0', '0', '1'], $this->client->getCrawler()->filter('.md-side-nav__count')->each(static fn ($count): string => $count->text()));

        $this->client->request('GET', '/');
        self::assertSelectorExists('.md-side-nav a[href="/dashboards"]');
    }

    public function testTheTilesShowNumbersTablesAndRecords(): void
    {
        self::signIn($this->client, 'seller@example.com', ['ROLE_SALES']);

        self::assertSame('4', $this->number(1));
        self::assertSame('1,300.00', $this->number(2));
        self::assertSame('0', $this->number(7));

        self::assertSame([
            ['Stage', 'Records', 'Sum of Amount', 'Average of Amount'],
            ['Closed, won', '2', '1,300.00', '650.00'],
            ['In progress', '1', '3,000.00', '3,000.00'],
            ['(none)', '1', '0.00', ''],
            ['Total', '4', '4,300.00', '1,433.33'],
        ], $this->table(3));

        // The latest month first; more of them than the tile shows.
        self::assertSame([['Closed on', 'Records'], ['March 2026', '2'], ['Total', '4']], $this->table(4));
        self::assertSelectorTextContains('.md-dashboard__foot', 'The first 1 rows');

        self::assertSame(['Acme', '2'], $this->table(5)[1]);

        self::assertSame([['Name', 'Amount', 'Customer'], ['Lamps <b>', '3,000.00', 'Acme'], ['Chairs', '1,200.50', 'Acme']], $this->table(6));
        self::assertSelectorTextContains('.md-dashboard__foot', 'The first 2 of 4');
        self::assertMatchesRegularExpression('~^/o/deal/[^/]+/edit$~', (string) $this->client->getCrawler()->filter('td a[data-turbo-frame="_top"]')->first()->attr('href'));

        $this->client->request('GET', '/d/sales/tiles/8');
        self::assertResponseStatusCodeSame(404);
    }

    public function testPeriodsAreWrittenForTheirReader(): void
    {
        $tiles = implode("\n", array_map(static fn (string $period): string => "  - { type: table, label: Deals, object: deal, group_by: closed_on, period: {$period}, sort: group, limit: 1 }", ['day', 'week', 'month', 'quarter', 'year']));
        self::getContainer()->get(DashboardAdministration::class)->create('periods', "label: Periods\ntiles:\n".$tiles);
        self::signIn($this->client, 'seller@example.com', ['ROLE_SALES']);
        $periods = array_map(fn (int $tile): string => $this->table($tile, 'periods')[1][0], range(1, 5));
        self::assertSame(['2/3/2026', '2026-W06', 'February 2026', 'Q1 2026', '2026'], $periods);
    }

    public function testADashboardOfOtherRolesIsNotFound(): void
    {
        self::signIn($this->client, 'clerk@example.com', [Permissions::record('deal', RecordAction::Read)]);
        foreach (['/d/sales', '/d/sales/tiles/1', '/d/nothing'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(404, $path);
        }
        $this->client->request('GET', '/dashboards');
        self::assertSelectorTextContains('main', 'There is no dashboard for you yet.');
        $this->client->request('GET', '/');
        self::assertSelectorNotExists('.md-side-nav a[href="/dashboards"]');
    }

    public function testATileGivesNoRightItsReaderHasNot(): void
    {
        $container = self::getContainer();
        $container->get(DashboardAdministration::class)->create('open', str_replace("roles: [ROLE_SALES]\n", '', self::SALES));

        // Neither the object nor why.
        self::signIn($this->client, 'nobody@example.com');
        $this->client->request('GET', '/d/open/tiles/1');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('turbo-frame', 'Not available to you.');
        self::assertSelectorNotExists('.md-dashboard__number');
        self::assertStringNotContainsString('Why, for who', (string) $this->client->getResponse()->getContent());
    }

    public function testOnlyTheRecordsInTheReadersScopeCount(): void
    {
        $container = self::getContainer();
        $container->get(DashboardAdministration::class)->create('open', str_replace("roles: [ROLE_SALES]\n", '', self::SALES));
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_WON', null, []);
        $container->get(RecordPoliciesInterface::class)->save(new RecordPolicy('ROLE_WON', 'deal', RecordAction::Read, RuleJson::decodeString('{"field":"stage","op":"eq","value":"won"}')));
        self::signIn($this->client, 'winner@example.com', ['ROLE_WON']);

        self::assertSame('2', $this->number(1, 'open'));
        self::assertSame(['Total', '2', '1,300.00', '650.00'], $this->table(3, 'open')[2]);
        // The customers are not theirs to read: no name, only the short form of an id.
        $customers = array_column($this->table(5, 'open'), 0);
        self::assertNotContains('Acme', $customers);
        self::assertStringStartsWith('#', $customers[1]);
    }

    public function testAFieldTheReaderMayNotReadLeavesItsColumnOrItsTileOut(): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->restrictField('deal', 'amount', \App\Module\Metadata\Contract\Dto\FieldRestriction::Read);
        self::signIn($this->client, 'seller@example.com', ['ROLE_SALES']);

        $this->client->request('GET', '/d/sales/tiles/2');
        self::assertSelectorTextContains('turbo-frame', 'Not available to you.');
        // Sorted on it, the order would tell the amounts.
        $this->client->request('GET', '/d/sales/tiles/6');
        self::assertSelectorTextContains('turbo-frame', 'Not available to you.');
        self::assertSame('4', $this->number(1));

        self::getContainer()->get(DashboardAdministration::class)->create('plain', "label: Plain\ntiles: [{ type: records, label: Deals, object: deal, fields: [name, stage] }]");
        self::assertSame('Rugs', $this->table(1, 'plain')[1][0]);
    }

    public function testWhoManagesTheModelSeesEveryDashboardAndWhyATileIsNotAvailable(): void
    {
        self::signIn($this->client, 'builder@example.com', [Permissions::ADMINISTER]);
        $this->client->request('GET', '/d/sales');
        self::assertSelectorExists('a[href="/admin/dashboards/sales"]');
        $this->client->request('GET', '/d/sales/tiles/1');
        self::assertSelectorTextContains('turbo-frame', 'the records of "deal" can\'t be read');
    }

    public function testADashboardIsItsWorkspaces(): void
    {
        $container = self::getContainer();
        self::useWorkspace($container, self::createWorkspace($container, 'globex', 'Globex'));
        $this->client->setServerParameter('HTTP_HOST', 'globex.localhost');
        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/d/sales');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/dashboards');
        self::assertSelectorNotExists('.md-tiles');
    }

    private function number(int $tile, string $dashboard = 'sales'): string
    {
        return $this->client->request('GET', '/d/'.$dashboard.'/tiles/'.$tile)->filter('.md-dashboard__number')->text();
    }

    /**
     * @return list<list<string>> the heading, the rows, the total
     */
    private function table(int $tile, string $dashboard = 'sales'): array
    {
        return $this->client->request('GET', '/d/'.$dashboard.'/tiles/'.$tile)->filter('turbo-frame#tile-'.$tile.' tr')->each(
            static fn ($row): array => $row->filter('th, td')->each(static fn ($cell): string => $cell->text()),
        );
    }
}
