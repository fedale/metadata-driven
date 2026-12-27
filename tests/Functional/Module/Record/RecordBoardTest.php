<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Record;

use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\Policy\RecordPolicy;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Rule\Contract\RuleJson;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The board of a grid view: a lane per value of a field, its records counted and totalled per
 * currency, within what its reader may read.
 */
final class RecordBoardTest extends WebTestCase
{
    use SignsIn;

    private const string VIEW = <<<'YAML'
        columns:
          - { field: stage, renderer: badge, options: { tones: { won: success } } }
          - name
          - amount
        sort: { name: asc }
        board:
          group_by: stage
          total: { field: amount, by: currency }
          default: true
        YAML;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::signInAsSuperAdmin($this->client);
        $metadata = $this->metadata();
        $metadata->createObject('deal', 'Deal', 'Deals');
        $metadata->createField('deal', 'name', 'text', 'Name', true);
        $metadata->createField('deal', 'stage', 'select', 'Stage', settings: ['options' => [
            ['value' => 'new', 'label' => 'New'], ['value' => 'won', 'label' => 'Won'], ['value' => 'lost', 'label' => 'Lost'],
        ]]);
        $metadata->createField('deal', 'amount', 'number', 'Amount', settings: ['decimals' => 2]);
        $metadata->createField('deal', 'currency', 'currency', 'Currency');
        $metadata->saveView('deal', ViewKind::Grid, 'main', self::VIEW);
        foreach ([
            ['Alpha', 'new', 1000, 'EUR'],
            ['Beta', 'new', 500, 'EUR'],
            ['Gamma', 'new', 700, 'USD'],
            ['Delta', 'won', 50, null],
            ['Epsilon', 'won', null, 'EUR'],
            ['Zeta', null, 9, 'EUR'],
        ] as [$name, $stage, $amount, $currency]) {
            $this->create($name, $stage, $amount, $currency);
        }
    }

    public function testShowsALanePerValueWithTotalsPerCurrency(): void
    {
        $this->client->request('GET', '/o/deal');
        self::assertResponseIsSuccessful();

        // In the order of the options, each with its label; the tone of the badge of the column.
        self::assertSame(['new' => 'New', 'won' => 'Won', 'lost' => 'Lost'], $this->eachLane('.gv-lane__title'));
        self::assertSelectorExists('[data-gv-lane="won"] .gv-badge--tone-success');
        self::assertSame(['new' => '3', 'won' => '2', 'lost' => '0'], $this->eachLane('.gv-lane__count'));
        // Two currencies are two totals, an amount without one is its own; Epsilon has none to add.
        self::assertSame(['EUR 1,500.00', 'USD 700.00'], $this->totals('new'));
        self::assertSame(['50.00 (Currency: –)'], $this->totals('won'));
        self::assertSame([], $this->totals('lost'));
        // The cards, sorted as the view says and titled with its first column but the lane's.
        self::assertSame(['Alpha', 'Beta', 'Gamma'], $this->cards('new'));
        self::assertSelectorNotExists('.gv-card [data-col-key="stage"]');
        // The filters above it are of the columns shown, not of the system ones, off.
        self::assertSame(['Stage', 'Name', 'Amount'], $this->client->getCrawler()->filter('.gv-filter-bar__label')->each(static fn ($label): string => trim($label->text())));
        // Zeta has no stage: told, not lost.
        self::assertSelectorTextSame('.gv-board__outside', 'Not in any lane: 1');
    }

    public function testTheTableIsASwitchAway(): void
    {
        $crawler = $this->client->request('GET', '/o/deal');
        $links = $crawler->filter('.gv-view-switcher a')->each(static fn ($link): string => (string) $link->attr('href'));
        self::assertCount(2, $links);

        $this->client->request('GET', $links[0]);
        self::assertSelectorNotExists('.gv-board');
        self::assertCount(6, $this->client->getCrawler()->filter('#gv-tbody-record_deal td[data-col-key="name"]'));
        $this->client->request('GET', $links[1]);
        self::assertSelectorExists('.gv-board');

        // Not its default: a table first.
        $this->metadata()->saveView('deal', ViewKind::Grid, 'main', str_replace("  default: true\n", '', self::VIEW."\n"));
        $this->client->request('GET', '/o/deal');
        self::assertSelectorNotExists('.gv-board');
        $this->client->request('GET', '/o/deal?view=board');
        self::assertSelectorExists('.gv-board');

        // A view without a board has nothing to switch to.
        $this->metadata()->saveView('deal', ViewKind::Grid, 'plain', 'columns: [name]');
        $this->client->request('GET', '/o/deal/grid/plain?view=board');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.gv-board');
        self::assertSelectorNotExists('.gv-view-switcher');
    }

    public function testCountsAndTotalsFollowTheFilters(): void
    {
        $this->client->request('GET', '/o/deal', ['fedaleForm' => ['name' => 'eta']]);
        self::assertSame(['new' => '1', 'won' => '0', 'lost' => '0'], $this->eachLane('.gv-lane__count'));
        self::assertSame(['EUR 500.00'], $this->totals('new'));

        // One on the lanes themselves empties the others.
        $this->client->request('GET', '/o/deal', ['fedaleForm' => ['stage' => 'won']]);
        self::assertSame(['new' => '0', 'won' => '2', 'lost' => '0'], $this->eachLane('.gv-lane__count'));
        self::assertSelectorNotExists('.gv-board__outside');
    }

    public function testLoadsTheRestOfALane(): void
    {
        for ($i = 1; $i <= 22; ++$i) {
            $this->create(\sprintf('Lost %02d', $i), 'lost', 1, 'EUR');
        }
        // On the page of another view, whose name stays in the url.
        $this->metadata()->saveView('deal', ViewKind::Grid, 'pipeline', self::VIEW);
        $crawler = $this->client->request('GET', '/o/deal/grid/pipeline');
        self::assertCount(20, $this->cards('lost'));
        self::assertSame(['EUR 22.00'], $this->totals('lost'));

        $url = (string) $crawler->filter('[data-gv-lane="lost"] .gv-lane__more')->attr('data-gv-next-url');
        self::assertStringStartsWith('/o/deal/grid/pipeline?', $url);
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame(['Lost 21', 'Lost 22'], $crawler->filter('.gv-card__title')->each(static fn ($title): string => trim($title->text())));
        self::assertSelectorNotExists('.gv-lane__more');
        self::assertSelectorNotExists('html .md-page__header');

        $this->client->request('GET', '/o/deal?_lane=stolen');
        self::assertResponseStatusCodeSame(404);
    }

    public function testNoTotalWithoutTheNumberOrTheCurrency(): void
    {
        self::signIn($this->client, 'reader@example.com', [Permissions::record('deal', RecordAction::Read)]);
        $this->client->request('GET', '/o/deal');
        self::assertSame(['EUR 1,500.00', 'USD 700.00'], $this->totals('new'));

        // Without the currency, the amounts would be one sum: none at all.
        $this->metadata()->restrictField('deal', 'currency', FieldRestriction::Read);
        $this->client->request('GET', '/o/deal');
        self::assertResponseIsSuccessful();
        self::assertSame(['new' => '3', 'won' => '2', 'lost' => '0'], $this->eachLane('.gv-lane__count'));
        self::assertSelectorNotExists('.gv-lane__totals');

        $this->metadata()->restrictField('deal', 'currency', null);
        $this->metadata()->restrictField('deal', 'amount', FieldRestriction::Read);
        $this->client->request('GET', '/o/deal');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.gv-lane__totals');
        self::assertStringNotContainsString('1,500', (string) $this->client->getResponse()->getContent());

        // Without the field of the lanes, the table alone, asked for or not.
        $this->metadata()->restrictField('deal', 'stage', FieldRestriction::Read);
        foreach (['/o/deal', '/o/deal?view=board'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('.gv-board');
        }
        self::assertStringNotContainsString('Won', (string) $this->client->getResponse()->getContent());
    }

    public function testCountsOnlyTheRecordsItsReaderMayRead(): void
    {
        self::getContainer()->get(WorkspaceRolesInterface::class)->createRole('ROLE_BUYER', null, []);
        self::getContainer()->get(RecordPoliciesInterface::class)->save(new RecordPolicy('ROLE_BUYER', 'deal', RecordAction::Read, RuleJson::decodeString('{"field":"currency","op":"eq","value":"USD"}')));
        self::signIn($this->client, 'buyer@example.com', ['ROLE_BUYER']);

        $this->client->request('GET', '/o/deal');
        self::assertResponseIsSuccessful();
        self::assertSame(['new' => '1', 'won' => '0', 'lost' => '0'], $this->eachLane('.gv-lane__count'));
        self::assertSame(['USD 700.00'], $this->totals('new'));
        self::assertSelectorNotExists('.gv-board__outside');
    }

    public function testTheTextsAreInTheLanguageOfTheReader(): void
    {
        $this->metadata()->translate('it', 'field.deal.currency', 'Valuta');
        $this->client->request('GET', '/o/deal', server: ['HTTP_ACCEPT_LANGUAGE' => 'it']);
        self::assertSelectorTextSame('.gv-board__outside', 'Fuori da queste colonne: 1');
        self::assertSame(['50,00 (Valuta: –)'], $this->totals('won'));
    }

    public function testAStatusMakesLanesAndASingleTotalSaysWhatItIs(): void
    {
        $this->metadata()->createField('deal', 'state', 'status', 'State', settings: [
            'states' => [['value' => 'open', 'label' => 'Open'], ['value' => 'closed', 'label' => 'Closed']],
            'transitions' => [['name' => 'close', 'label' => 'Close', 'from' => ['open'], 'to' => 'closed', 'roles' => []]],
        ]);
        $this->create('Eta', 'new', 3, 'EUR');
        $this->metadata()->saveView('deal', ViewKind::Grid, 'states', "columns: [amount, name]\nboard: { group_by: state, title: name, total: { field: amount } }");

        $this->client->request('GET', '/o/deal/grid/states?view=board&sort=name');
        self::assertResponseIsSuccessful();
        self::assertSame(['open' => 'Open', 'closed' => 'Closed'], $this->eachLane('.gv-lane__title'));
        self::assertContains('Eta', $this->cards('open'));
        self::assertStringStartsWith('Amount: ', $this->totals('open')[0]);
        self::assertCount(1, $this->totals('open'));
    }

    private function create(string $name, ?string $stage, ?int $amount, ?string $currency): void
    {
        self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('deal', ['name' => $name, 'stage' => $stage, 'amount' => $amount, 'currency' => $currency]));
    }

    /**
     * @return array<string, string> the text of one element of each lane
     */
    private function eachLane(string $selector): array
    {
        $texts = [];
        foreach ($this->client->getCrawler()->filter('[data-gv-lane]')->each(static fn ($lane): array => [(string) $lane->attr('data-gv-lane'), trim($lane->filter($selector)->text())]) as [$lane, $text]) {
            $texts[$lane] = $text;
        }

        return $texts;
    }

    /**
     * @return list<string>
     */
    private function totals(string $lane): array
    {
        return $this->client->getCrawler()->filter(\sprintf('[data-gv-lane="%s"] .gv-lane__totals li', $lane))->each(static fn ($total): string => trim($total->text()));
    }

    /**
     * @return list<string>
     */
    private function cards(string $lane): array
    {
        return $this->client->getCrawler()->filter(\sprintf('[data-gv-lane="%s"] .gv-card__title', $lane))->each(static fn ($title): string => trim($title->text()));
    }

    private function metadata(): MetadataManagerInterface
    {
        return self::getContainer()->get(MetadataManagerInterface::class);
    }
}
