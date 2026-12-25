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
use App\Module\Dashboard\Domain\Exception\InvalidDashboard;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Rule\Contract\RuleJson;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The charts of a dashboard, the filters its tiles share, and the records behind what they show.
 */
final class DashboardChartsAndFiltersTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use SignsIn;

    private const string SALES = <<<'YAML'
        label: Sales
        filters:
          - { name: period, type: period, label: Closed, fields: { deal: closed_on } }
          - { name: customer, type: record, object: customer, label: Customer, fields: { deal: customer } }
          - { name: stage, type: choice, label: Stage, fields: { deal: stage } }
          - { name: active, type: choice, label: Active, default: true, fields: { customer: active } }
        tiles:
          - { type: number, label: Amount, object: deal, value: sum.amount }
          - { type: line, label: By month, object: deal, group_by: closed_on, value: sum.amount }
          - { type: bar, label: By city, object: deal, group_by: customer.city, value: sum.amount }
          - { type: pie, label: By stage, object: deal, group_by: stage }
          - { type: pie, label: Largest, object: deal, group_by: name, value: sum.amount, limit: 2 }
          - { type: table, label: Of Rome, object: deal, group_by: stage, filters: [{ field: customer.city, value: Rome }] }
          - { type: number, label: Customers, object: customer }
          - { type: bar, label: Average, object: deal, group_by: closed_on, value: avg.amount, limit: 2 }
        YAML;

    private KernelBrowser $client;
    private string $acme;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $container = self::getContainer();
        $metadata = $container->get(MetadataManagerInterface::class);
        $metadata->createObject('customer', 'Customer', 'Customers');
        $metadata->createField('customer', 'name', 'text', 'Name');
        $metadata->createField('customer', 'city', 'text', 'City');
        $metadata->createField('customer', 'active', 'boolean', 'Active');
        $metadata->createObject('deal', 'Deal', 'Deals');
        $metadata->createField('deal', 'name', 'text', 'Name');
        $metadata->createField('deal', 'stage', 'select', 'Stage', settings: ['options' => [['value' => 'open', 'label' => 'In progress'], ['value' => 'lost', 'label' => 'Lost'], ['value' => 'won', 'label' => 'Won']]]);
        $metadata->createField('deal', 'amount', 'number', 'Amount', settings: ['decimals' => 2]);
        $metadata->createField('deal', 'closed_on', 'date', 'Closed on');
        $metadata->createField('deal', 'customer', 'relation', 'Customer', settings: ['target' => 'customer']);
        $records = $container->get(RecordManagerInterface::class);
        $this->acme = $records->create(new RecordInput('customer', ['name' => 'Acme', 'city' => 'Rome', 'active' => true]))->id;
        $globex = $records->create(new RecordInput('customer', ['name' => 'Globex', 'city' => 'Milan', 'active' => false]))->id;
        foreach ([
            ['Chairs', 'won', '1200.50', '2026-02-03', $this->acme],
            ['Tables', 'won', '99.50', '2026-02-28', null],
            ['Lamps', 'open', '3000', '2026-05-12', $globex],
            ['Rugs', null, '700', null, $this->acme],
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

    public function testALineGoesAlongEveryPeriod(): void
    {
        $this->signInAsSeller();
        self::assertSame([['February 2026', 1300], ['March 2026', 0], ['April 2026', 0], ['May 2026', 3000]], $this->points(2));
        self::assertSelectorExists('canvas[role="img"][aria-label^="Chart: By month"]');
        // The table has what the chart can't show, the records without a date.
        self::assertSame([['February 2026', '1,300.00'], ['March 2026', '0.00'], ['April 2026', '0.00'], ['May 2026', '3,000.00'], ['(none)', '700.00']], $this->rows());
        self::assertSelectorCount(3, 'tbody a[href*="/tiles/2/records?group="]');

        // An average of nothing is a gap, not a zero.
        self::assertSame([['April 2026', null], ['May 2026', 3000]], $this->points(8));
        self::assertSelectorTextContains('.md-dashboard__foot', 'the total counts them all');
    }

    public function testBarsGroupByAFieldOfARelatedRecord(): void
    {
        $this->signInAsSeller();
        self::assertSame([['Milan', 3000], ['Rome', 1900.5], ['(none)', 99.5]], $this->points(3));
        self::assertSelectorTextContains('thead', 'Customer: City');
        self::assertSame([['Won', '1'], ['(none)', '1']], $this->rowsOf(6));

        $this->client->request('GET', '/d/sales/tiles/3/records?group=Rome');
        self::assertSame(['Rugs', 'Chairs'], $this->names());
        self::assertSelectorTextSame('h1', 'By city: Rome');
        $this->client->request('GET', '/d/sales/tiles/3/records?group=');
        self::assertSame(['Tables'], $this->names());
        self::assertSelectorTextSame('h1', 'By city: (none)');
    }

    public function testThePartsOfAPieAddUp(): void
    {
        $this->signInAsSeller();
        // In the order of the options, each with its color: "lost", the second, has no record.
        self::assertSame([['In progress', 1, 1], ['Won', 2, 3], ['(none)', 1, 4]], $this->points(4, 'slot'));
        self::assertSame([['In progress', '1', '25.0%'], ['Won', '2', '50.0%'], ['(none)', '1', '25.0%']], $this->rows());

        self::assertSame([['Lamps', 3000, 1], ['Chairs', 1200.5, 2], ['Others', 799.5, 0]], $this->points(5, 'slot'));
        self::assertSame(['Others', '799.50', '16.0%'], $this->rows()[2]);
        self::assertSelectorCount(2, 'tbody a');

        // Below zero there is no part of a whole: the values alone.
        self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('deal', ['name' => 'Refund', 'amount' => '-9000']));
        self::assertSame([], $this->points(5));
        self::assertSelectorTextContains('turbo-frame', "These values can't be drawn");
        self::assertSelectorExists('tbody tr');
    }

    public function testBarsAndLinesAreSplitInSeries(): void
    {
        self::getContainer()->get(DashboardAdministration::class)->create('split', <<<'YAML'
            label: Split
            tiles:
              - { type: bar, label: Stages, object: deal, group_by: closed_on, split_by: stage, value: sum.amount }
              - { type: line, label: Cities, object: deal, group_by: closed_on, split_by: customer.city, value: avg.amount }
              - { type: bar, label: Largest, object: deal, group_by: name, split_by: stage, limit: 2, sort: -sum.amount, value: sum.amount }
            YAML);
        $this->signInAsSeller();

        // The options in their order, each with its color: "lost", the second, has no record.
        $chart = $this->client->request('GET', '/d/split/tiles/1')->filter('[data-controller="dashboard-chart"]');
        self::assertSame([['In progress', 1, [0, 0, 0, 3000]], ['Won', 3, [1300, 0, 0, 0]], ['(none)', 4, [0, 0, 0, 0]]], $this->series($chart));
        self::assertSame('true', $chart->attr('data-dashboard-chart-stacked-value'));
        self::assertSelectorTextContains('.md-dashboard__legend', 'Stage');
        self::assertSelectorCount(3, '.md-dashboard__legend li');
        self::assertSame(['Closed on', 'In progress', 'Won', '(none)', 'Sum of Amount'], $this->client->getCrawler()->filter('thead th')->each(static fn (Crawler $cell): string => $cell->text()));
        self::assertSame([['February 2026', '0.00', '1,300.00', '0.00', '1,300.00'], ['March 2026', '0.00', '0.00', '0.00', '0.00'], ['April 2026', '0.00', '0.00', '0.00', '0.00'], ['May 2026', '3,000.00', '0.00', '0.00', '3,000.00'], ['(none)', '0.00', '0.00', '700.00', '700.00']], $this->rows());
        self::assertSame(['3,000.00', '1,300.00', '700.00', '5,000.00'], $this->client->getCrawler()->filter('tfoot td')->each(static fn (Crawler $cell): string => $cell->text()));

        // Behind a part of a bar, and behind the records with neither.
        $this->client->click($this->client->getCrawler()->filter('tbody tr')->first()->filter('td')->eq(2)->filter('a')->link());
        self::assertSelectorTextSame('h1', 'Stages: February 2026 · Won');
        self::assertSame(['Tables', 'Chairs'], $this->names());
        $this->client->request('GET', '/d/split/tiles/1/records?group=&_series=');
        self::assertSame(['Rugs'], $this->names());

        // Averages are side by side, and none is none.
        $chart = $this->client->request('GET', '/d/split/tiles/2')->filter('[data-controller="dashboard-chart"]');
        self::assertSame('false', $chart->attr('data-dashboard-chart-stacked-value'));
        self::assertEqualsCanonicalizing([['Milan', [null, null, null, 3000]], ['Rome', [1200.5, null, null, null]], ['(none)', [99.5, null, null, null]]], array_map(static fn (array $series): array => [$series[0], $series[2]], $this->series($chart)));

        // The bars left out are in no series.
        self::assertSame([['Lamps', '3,000.00', '0.00', '0.00', '3,000.00'], ['Chairs', '0.00', '1,200.50', '0.00', '1,200.50']], $this->splitRows('/d/split/tiles/3'));
        self::assertSame([['Closed on', 'In progress', 'Won', '(none)', 'Sum of Amount'], ['February 2026', '0', '1300', '0', '1300']], \array_slice($this->export('/d/split/tiles/1/export.csv'), 0, 2));
    }

    public function testTheSmallestSeriesAreOneTogether(): void
    {
        $records = self::getContainer()->get(RecordManagerInterface::class);
        foreach (range(1, 6) as $i) {
            $records->create(new RecordInput('deal', ['name' => 'Big '.$i, 'stage' => 'lost', 'amount' => (string) (10000 * $i), 'closed_on' => '2026-05-01']));
        }
        self::getContainer()->get(DashboardAdministration::class)->create('split', "label: Split\ntiles:\n  - { type: bar, label: Names, object: deal, group_by: closed_on, split_by: name, value: sum.amount }\n  - { type: line, label: Average, object: deal, group_by: closed_on, split_by: name, value: avg.amount }\n");
        $this->signInAsSeller();
        $series = $this->series($this->client->request('GET', '/d/split/tiles/1')->filter('[data-controller="dashboard-chart"]'));
        self::assertSame(['Big 6', 'Big 5', 'Big 4', 'Big 3', 'Big 2', 'Big 1', 'Others'], array_column($series, 0));
        self::assertSame(['Others', 0, [1300, 0, 0, 3000]], $series[6]);
        // They are no one's to open.
        self::assertSelectorNotExists('tbody tr:first-child td:nth-child(8) a');
        // An average has no rest to tell.
        self::assertCount(6, $this->series($this->client->request('GET', '/d/split/tiles/2')->filter('[data-controller="dashboard-chart"]')));
    }

    public function testASplitIsCheckedAsTheRestOfTheTile(): void
    {
        $dashboards = self::getContainer()->get(DashboardAdministration::class);
        foreach ([
            '{ type: bar, group_by: stage, split_by: stage' => 'another field than group_by',
            '{ type: bar, group_by: stage, split_by: closed_on' => 'is a date',
            '{ type: bar, group_by: stage, split_by: nothing' => 'has no field "nothing"',
            '{ type: pie, group_by: stage, split_by: name' => 'there is no such key here',
        ] as $tile => $error) {
            try {
                $dashboards->create('wrong', "label: Wrong\ntiles:\n  - ".$tile.', label: Wrong, object: deal }');
                self::fail($tile);
            } catch (InvalidDashboard $e) {
                self::assertStringContainsString($error, $e->getMessage());
            }
        }

        // A series tells nothing of an object its reader may not read.
        $dashboards->create('split', "label: Split\ntiles:\n  - { type: bar, label: Cities, object: deal, group_by: stage, split_by: customer.city }\n");
        self::signIn($this->client, 'clerk@example.com', [Permissions::record('deal', RecordAction::Read)]);
        $this->client->request('GET', '/d/split/tiles/1');
        self::assertSelectorTextContains('turbo-frame', 'Not available to you.');
    }

    public function testAFilterOfATileMovesWithToday(): void
    {
        $dashboards = self::getContainer()->get(DashboardAdministration::class);
        $source = "label: Moving\nfilters:\n  - { name: period, type: period, label: Period, fields: { deal: closed_on } }\ntiles:\n";
        foreach (['this_month', 'last_7_days', 'next_7_days', 'next_30_days'] as $period) {
            $source .= '  - { type: number, label: '.$period.', object: deal, filters: [{ field: closed_on, operator: period, value: '.$period." }] }\n";
        }
        $dashboards->create('moving', $source);
        $this->signInAsSeller();

        // Chairs is of 3 February, Tables of 28 February.
        foreach ([
            '2026-02-03' => ['2', '1', '1', '2'],
            '2026-02-09' => ['2', '1', '0', '1'],
            '2026-02-10' => ['2', '0', '0', '1'],
            '2026-02-28' => ['2', '1', '1', '1'],
            '2026-03-01' => ['0', '1', '0', '0'],
        ] as $today => $counts) {
            self::mockTime(new \DateTimeImmutable($today.' 12:00 UTC'));
            self::assertSame($counts, array_map(fn (int $tile): string => $this->number('/d/moving/tiles/'.$tile), [1, 2, 3, 4]), $today);
        }

        // The records behind it are the same, and a filter of the page on the same date holds too.
        self::mockTime(new \DateTimeImmutable('2026-02-28 12:00 UTC'));
        $this->client->request('GET', '/d/moving/tiles/2/records');
        self::assertSame(['Tables'], $this->names());
        self::assertSame('1', $this->number('/d/moving/tiles/1?period=custom&period_to=2026-02-27'));
        self::assertSame('0', $this->number('/d/moving/tiles/1?period=last_month'));
    }

    public function testAPeriodIsOneOfThoseKnownOnADate(): void
    {
        $dashboards = self::getContainer()->get(DashboardAdministration::class);
        foreach ([
            '{ field: name, operator: period, value: today }' => '"name" is no date',
            '{ field: customer.city, operator: period, value: today }' => '"customer.city" is no date',
            '{ field: closed_on, operator: period, value: soon }' => 'tiles.1.filters.1.value must be one of: today, this_week',
            '{ field: closed_on, operator: period, value: $TODAY }' => 'must be one of: today',
            '{ field: closed_on, operator: period }' => 'must be one of: today',
            '{ field: closed_on, value: this_month }' => 'closed_on',
        ] as $filter => $error) {
            try {
                $dashboards->create('wrong', "label: Wrong\ntiles:\n  - { type: number, label: Wrong, object: deal, filters: [".$filter."] }\n");
                self::fail($filter);
            } catch (InvalidDashboard $e) {
                self::assertStringContainsString($error, $e->getMessage());
            }
        }
    }

    public function testTheRecordsBehindAPeriodAndANumber(): void
    {
        $this->signInAsSeller();
        $link = $this->client->request('GET', '/d/sales/tiles/2')->filter('tbody a')->first();
        self::assertSame('/d/sales/tiles/2/records?group=2026-02', $link->attr('href'));
        $this->client->request('GET', '/d/sales/tiles/2/records?group=2026-02');
        self::assertSame(['Tables', 'Chairs'], $this->names());
        self::assertSelectorTextContains('main', '2 records');
        self::assertSelectorExists('tbody a[href^="/o/deal/"]');

        $this->client->request('GET', '/d/sales/tiles/1');
        $this->client->click($this->client->getCrawler()->filter('.md-dashboard__number a')->link());
        self::assertCount(4, $this->names());

        $this->client->request('GET', '/d/sales/tiles/4/records?group=won');
        self::assertSelectorTextSame('h1', 'By stage: Won');
        self::assertSame(['Name', 'Stage', 'Amount', 'Closed on', 'Customer'], $this->client->getCrawler()->filter('thead th')->each(static fn (Crawler $cell): string => $cell->text()));
        // No such month: nothing, rather than every record.
        foreach (['2026-13', 'x'] as $group) {
            $this->client->request('GET', '/d/sales/tiles/2/records?group='.$group);
            self::assertSelectorTextContains('main', 'Not available to you.');
            self::assertSelectorNotExists('tbody');
        }
    }

    public function testTheFiltersOfThePageReachTheTilesTheyAreOn(): void
    {
        $this->signInAsSeller();
        $page = $this->client->request('GET', '/d/sales?period=custom&period_from=2026-02-01&period_to=2026-02-28&customer='.$this->acme.'&stage=won');
        self::assertResponseIsSuccessful();
        self::assertSame(['custom', $this->acme, 'won', 'true'], array_map(static fn (string $name): ?string => $page->filter('select[name="'.$name.'"] option[selected]')->attr('value'), ['period', 'customer', 'stage', 'active']));
        self::assertSame('2026-02-28', $page->filter('input[name="period_to"]')->attr('value'));
        self::assertSelectorTextContains('select[name="customer"]', 'Acme');
        self::assertSelectorTextContains('select[name="stage"]', 'All');
        self::assertSelectorTextContains('select[name="period"]', 'Last 12 months');
        $tile = (string) $page->filter('#tile-1')->attr('src');
        self::assertStringContainsString('period_from=2026-02-01', $tile);

        self::assertSame('1,200.50', $this->client->request('GET', $tile)->filter('.md-dashboard__number')->text());
        // To the last day of the period, that day included.
        self::assertSame('1,300.00', $this->number('/d/sales/tiles/1?period=custom&period_to=2026-02-28'));
        $this->client->request('GET', '/d/sales/tiles/2/records?group=2026-02&stage=won&customer='.$this->acme);
        self::assertSame(['Chairs'], $this->names());
        self::assertSelectorTextContains('main', 'Customer: Acme · Stage: Won');
        self::assertSelectorExists('a[href="/d/sales?customer='.$this->acme.'&stage=won"]');

        // The customers have none of them but their own, on until the reader empties it.
        self::assertSame('1', $this->number('/d/sales/tiles/7?stage=won'));
        self::assertSelectorTextContains('.md-dashboard__foot', 'Not filtered by: Stage');
        self::assertSame('2', $this->number('/d/sales/tiles/7?active='));
        self::assertSelectorExists('a[href="/d/sales/tiles/7/records?active="]');
    }

    public function testAValueThatIsNoneFiltersNothing(): void
    {
        $this->signInAsSeller();
        $wrong = '?period=sometimes&customer=nobody&stage=nothing&active[]=1';
        self::assertSame('5,000.00', $this->number('/d/sales/tiles/1'.$wrong));
        $page = $this->client->request('GET', '/d/sales'.$wrong);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('select[name="stage"] option[value="won"][selected]'));
        // Days that are none: a period without bounds.
        self::assertSame('5,000.00', $this->number('/d/sales/tiles/1?period=custom&period_from=2026-02-31'));
        self::assertSame('5,000.00', $this->number('/d/sales/tiles/1?customer=0198c2f0-0000-7000-8000-000000000000'));
    }

    public function testNoChoiceNorGroupTellsWhatTheReaderMayNotRead(): void
    {
        $container = self::getContainer();
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_ROME', null, []);
        $container->get(RecordPoliciesInterface::class)->save(new RecordPolicy('ROLE_ROME', 'customer', RecordAction::Read, RuleJson::decodeString('{"field":"city","op":"eq","value":"Rome"}')));
        $globex = $container->get(\App\Module\Record\Contract\RecordFinderInterface::class)->findBy('customer', 'name', 'Globex')?->id;
        self::signIn($this->client, 'roman@example.com', ['ROLE_ROME', Permissions::record('deal', RecordAction::Read)]);
        // Milan is out of their scope: as without a customer.
        self::assertSame([['(none)', 3099.5], ['Rome', 1900.5]], $this->points(3));
        $page = $this->client->request('GET', '/d/sales?customer='.$globex);
        self::assertStringNotContainsString('Globex', $page->html());
        $this->client->request('GET', '/d/sales/tiles/3/records?group=Milan');
        self::assertSelectorNotExists('tbody');

        // Without the customers there is neither the filter nor the tile that reads their cities.
        self::signIn($this->client, 'clerk@example.com', [Permissions::record('deal', RecordAction::Read)]);
        $page = $this->client->request('GET', '/d/sales');
        self::assertCount(0, $page->filter('select[name="customer"], select[name="active"]'));
        self::assertCount(1, $page->filter('select[name="stage"]'));
        foreach (['/d/sales/tiles/3', '/d/sales/tiles/3/records?group=Rome', '/d/sales/tiles/6'] as $path) {
            $this->client->request('GET', $path);
            self::assertSelectorTextContains('body', 'Not available to you.');
        }
        self::signIn($this->client, 'nobody@example.com');
        $this->client->request('GET', '/d/sales/tiles/1/records');
        self::assertSelectorTextContains('main', 'Not available to you.');
        self::assertSelectorNotExists('tbody');
    }

    public function testTheRowsOfATileAreDownloaded(): void
    {
        $this->signInAsSeller();
        $link = $this->client->request('GET', '/d/sales/tiles/5?customer='.$this->acme)->filter('.md-dashboard__export a')->first();
        self::assertSame('/d/sales/tiles/5/export.xlsx?customer='.$this->acme, $link->attr('href'));
        self::assertSame('false', $link->attr('data-turbo'));

        // Numbers as numbers; every row, where the tile shows two and the others together.
        self::assertSame([['Name', 'Sum of Amount', 'Share'], ['Lamps', '3000', '60'], ['Chairs', '1200.5', '24'], ['Rugs', '700', '14'], ['Tables', '99.5', '2']], $this->export('/d/sales/tiles/5/export.csv'));
        self::assertResponseHeaderSame('Content-Disposition', 'attachment; filename=sales-largest.csv');
        // The page's filters hold; an average of nothing is empty; the periods are named as on the page.
        self::assertSame([['Name', 'Sum of Amount', 'Share'], ['Chairs', '1200.5', '63.2'], ['Rugs', '700', '36.8']], $this->export('/d/sales/tiles/5/export.csv?customer='.$this->acme));
        self::assertSame([['Closed on', 'Average of Amount'], ['February 2026', '650'], ['March 2026', ''], ['April 2026', ''], ['May 2026', '3000'], ['(none)', '700']], $this->export('/d/sales/tiles/8/export.csv'));

        $this->client->request('GET', '/d/sales/tiles/5/export.xlsx');
        self::assertResponseHeaderSame('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        self::assertStringStartsWith('PK', (string) $this->client->getResponse()->getContent());

        // A number has no rows.
        $this->client->request('GET', '/d/sales/tiles/1');
        self::assertSelectorNotExists('.md-dashboard__export');
        $this->client->request('GET', '/d/sales/tiles/1/export.csv');
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheRecordsOfAListAreDownloadedInTheReadersFormatsButTheirNumbers(): void
    {
        self::getContainer()->get(DashboardAdministration::class)->create('list', "label: List\ntiles:\n  - { type: records, label: Deals, object: deal, fields: [name, amount, closed_on, stage], sort: amount, limit: 1 }\n");
        $this->signInAsSeller();
        self::assertSame([
            ['Name', 'Amount', 'Closed on', 'Stage'],
            ['Tables', '99.5', '2/28/2026', 'Won'],
            ['Rugs', '700', '', ''],
            ['Chairs', '1200.5', '2/3/2026', 'Won'],
            ['Lamps', '3000', '5/12/2026', 'In progress'],
        ], $this->export('/d/list/tiles/1/export.csv'));
    }

    public function testADownloadGivesNoRightItsReaderHasNot(): void
    {
        self::signIn($this->client, 'clerk@example.com', [Permissions::record('deal', RecordAction::Read)]);
        // By the city of customers they may not read.
        $this->client->request('GET', '/d/sales/tiles/3/export.csv');
        self::assertResponseStatusCodeSame(404);
        $container = self::getContainer();
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_WON', null, []);
        $container->get(RecordPoliciesInterface::class)->save(new RecordPolicy('ROLE_WON', 'deal', RecordAction::Read, RuleJson::decodeString('{"field":"stage","op":"eq","value":"won"}')));
        self::signIn($this->client, 'winner@example.com', ['ROLE_WON']);
        self::assertSame(['Name', 'Chairs', 'Tables'], array_column($this->export('/d/sales/tiles/5/export.csv'), 0));
        self::signIn($this->client, 'nobody@example.com');
        $this->client->request('GET', '/d/sales/tiles/5/export.xlsx');
        self::assertResponseStatusCodeSame(404);
    }

    private function signInAsSeller(): void
    {
        self::signIn($this->client, 'seller@example.com', ['ROLE_SALES']);
    }

    /**
     * @return list<list<mixed>> what a tile's chart draws: the name and the value of each point
     */
    private function points(int $tile, string ...$more): array
    {
        $chart = $this->client->request('GET', '/d/sales/tiles/'.$tile)->filter('[data-controller="dashboard-chart"]');
        if (0 === $chart->count()) {
            return [];
        }
        $points = json_decode((string) $chart->attr('data-dashboard-chart-points-value'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($points);
        $read = [];
        foreach ($points as $point) {
            self::assertIsArray($point);
            $read[] = array_map(static fn (string $key): mixed => $point[$key] ?? null, ['label', 'value', ...array_values($more)]);
        }

        return $read;
    }

    private function number(string $path): string
    {
        return $this->client->request('GET', $path)->filter('.md-dashboard__number')->text();
    }

    /**
     * @return list<list<string|null>> the lines of a CSV
     */
    private function export(string $path): array
    {
        $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();
        $csv = (string) $this->client->getResponse()->getContent();
        self::assertStringStartsWith("\xEF\xBB\xBF", $csv);

        return array_map(static fn (string $line): array => str_getcsv($line, escape: ''), explode("\n", trim(substr($csv, 3))));
    }

    /**
     * @return list<list<string>> of the table of the page just read
     */
    private function rows(): array
    {
        return $this->client->getCrawler()->filter('tbody tr')->each(
            static fn (Crawler $row): array => $row->filter('td')->each(static fn (Crawler $cell): string => $cell->text()),
        );
    }

    /**
     * @return list<list<string>>
     */
    private function rowsOf(int $tile): array
    {
        $this->client->request('GET', '/d/sales/tiles/'.$tile);

        return $this->rows();
    }

    /**
     * @return list<list<string>>
     */
    private function splitRows(string $path): array
    {
        $this->client->request('GET', $path);

        return $this->rows();
    }

    /**
     * @return list<array{string, int, list<mixed>}> the name, the color and the values of each series
     */
    private function series(Crawler $chart): array
    {
        /** @var list<array{label: string, slot: int, values: list<array{value: mixed}>}> $series */
        $series = json_decode((string) $chart->attr('data-dashboard-chart-series-value'), true, flags: \JSON_THROW_ON_ERROR);

        return array_map(static fn (array $one): array => [$one['label'], $one['slot'], array_column($one['values'], 'value')], $series);
    }

    /**
     * @return list<string> the records listed by the page just read
     */
    private function names(): array
    {
        self::assertResponseIsSuccessful();

        return array_map(static fn (array $row): string => $row[0] ?? '', $this->rows());
    }
}
