<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Dashboard;

use App\Module\Dashboard\Application\DashboardAdministration;
use App\Module\Dashboard\Application\DashboardYaml;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The first dashboard proposed from an object or from a form: what it holds, and that it can be
 * saved as it is.
 */
final class DashboardProposalTest extends WebTestCase
{
    use SignsIn;

    private KernelBrowser $client;
    private MetadataManagerInterface $metadata;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::signInAsSuperAdmin($this->client);
        $this->metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $this->metadata->createObject('customer', 'Customer', 'Customers');
        $this->metadata->createField('customer', 'name', 'text', 'Name');
        $this->metadata->createObject('deal', 'Deal', 'Deals');
        $this->metadata->createField('deal', 'code', 'text', 'Code');
        $this->metadata->createField('deal', 'signed', 'boolean', 'Signed');
        $this->metadata->createField('deal', 'stage', 'select', 'Stage', settings: ['options' => [['value' => 'open', 'label' => 'In progress'], ['value' => 'won', 'label' => 'Won']]]);
        $this->metadata->createField('deal', 'rating', 'number', 'Rating');
        $this->metadata->createField('deal', 'amount', 'number', 'Amount', settings: ['decimals' => 2]);
        $this->metadata->createField('deal', 'closed_on', 'date', 'Closed on');
        $this->metadata->createField('deal', 'customer', 'relation', 'Customer', settings: ['target' => 'customer']);
        $this->metadata->createObject('line', 'Line', 'Lines');
        $this->metadata->createField('line', 'deal', 'relation', 'Deal', settings: ['target' => 'deal']);
        $this->metadata->createField('line', 'kind', 'select', 'Kind', settings: ['options' => [['value' => 'work', 'label' => 'Work'], ['value' => 'goods', 'label' => 'Goods']]]);
    }

    public function testFromAnObject(): void
    {
        $this->client->request('GET', '/admin/objects/deal/fields');
        $crawler = $this->client->clickLink('Propose a dashboard');
        self::assertSame('deal', $crawler->filter('[name="dashboard[name]"]')->attr('value'));
        self::assertSame([
            'label' => 'Deals',
            'filters' => [
                ['name' => 'closed_on', 'type' => 'period', 'label' => 'Closed on', 'fields' => ['deal' => 'closed_on']],
                ['name' => 'customer', 'type' => 'record', 'label' => 'Customer', 'object' => 'customer', 'fields' => ['deal' => 'customer']],
                ['name' => 'stage', 'type' => 'choice', 'label' => 'Stage', 'fields' => ['deal' => 'stage']],
            ],
            'tiles' => [
                ['type' => 'number', 'label' => 'Deals', 'object' => 'deal', 'value' => 'count', 'width' => 4],
                ['type' => 'number', 'label' => 'Sum of Amount', 'object' => 'deal', 'value' => 'sum.amount', 'width' => 4],
                ['type' => 'number', 'label' => 'Average of Rating', 'object' => 'deal', 'value' => 'avg.rating', 'width' => 4],
                ['type' => 'line', 'label' => 'Sum of Amount by Closed on', 'object' => 'deal', 'group_by' => 'closed_on', 'value' => 'sum.amount'],
                ['type' => 'pie', 'label' => 'Deals by Stage', 'object' => 'deal', 'group_by' => 'stage', 'value' => 'count'],
                ['type' => 'pie', 'label' => 'Deals by Signed', 'object' => 'deal', 'group_by' => 'signed', 'value' => 'count'],
                ['type' => 'bar', 'label' => 'Sum of Amount by Customer', 'object' => 'deal', 'group_by' => 'customer', 'value' => 'sum.amount'],
                ['type' => 'records', 'label' => 'Latest Deals', 'object' => 'deal', 'fields' => ['code', 'signed', 'stage', 'rating', 'amount'], 'width' => 12],
            ],
        ], $this->proposed($crawler));

        // Nothing is kept until it is saved, and then under a name of its own.
        self::assertNull(self::getContainer()->get(DashboardAdministration::class)->find('deal'));
        $this->client->submitForm('Save');
        self::assertResponseRedirects('/admin/dashboards/deal', 303);
        $crawler = $this->client->request('GET', '/admin/dashboards/new?from=object:deal');
        self::assertSame('deal_2', $crawler->filter('[name="dashboard[name]"]')->attr('value'));
        $this->client->request('GET', '/d/deal');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(8, '.md-dashboard__tile');
    }

    public function testFromAForm(): void
    {
        $this->metadata->saveForm('order', <<<'YAML'
            label: Order
            object: deal
            fields: [closed_on, customer]
            sections:
              - { name: lines, label: Lines, object: line, via: deal, mode: many }
            YAML);
        $this->client->request('GET', '/admin/forms/order');
        $crawler = $this->client->clickLink('Propose a dashboard');
        self::assertSame('order', $crawler->filter('[name="dashboard[name]"]')->attr('value'));
        self::assertSame([
            'label' => 'Order',
            'filters' => [
                ['name' => 'closed_on', 'type' => 'period', 'label' => 'Closed on', 'fields' => ['deal' => 'closed_on', 'line' => 'deal.closed_on']],
                ['name' => 'customer', 'type' => 'record', 'label' => 'Customer', 'object' => 'customer', 'fields' => ['deal' => 'customer', 'line' => 'deal.customer']],
            ],
            'tiles' => [
                ['type' => 'number', 'label' => 'Deals', 'object' => 'deal', 'value' => 'count', 'width' => 6],
                ['type' => 'number', 'label' => 'Lines', 'object' => 'line', 'value' => 'count', 'width' => 6],
                ['type' => 'line', 'label' => 'Deals by Closed on', 'object' => 'deal', 'group_by' => 'closed_on', 'value' => 'count'],
                ['type' => 'bar', 'label' => 'Deals by Customer', 'object' => 'deal', 'group_by' => 'customer', 'value' => 'count'],
                ['type' => 'pie', 'label' => 'Lines by Kind', 'object' => 'line', 'group_by' => 'kind', 'value' => 'count', 'width' => 12],
                ['type' => 'records', 'label' => 'Latest Deals', 'object' => 'deal', 'fields' => ['closed_on', 'customer'], 'width' => 12],
            ],
        ], $this->proposed($crawler));
        $this->client->submitForm('Save');
        self::assertResponseRedirects('/admin/dashboards/order', 303);
    }

    public function testFromAnObjectWithLittle(): void
    {
        $this->metadata->createObject('empty', 'Empty', 'Empties');
        $crawler = $this->client->request('GET', '/admin/dashboards/new?from=object:empty');
        self::assertSame(['label' => 'Empties', 'tiles' => [['type' => 'number', 'label' => 'Empties', 'object' => 'empty', 'value' => 'count', 'width' => 12]]], $this->proposed($crawler));
        $this->client->submitForm('Save');
        self::assertResponseRedirects('/admin/dashboards/empty', 303);

        // A field only some may read, and what a formula computes from it, is not proposed to everyone.
        $this->metadata->createField('empty', 'pay', 'number', 'Pay', settings: ['decimals' => 2]);
        $this->metadata->createField('empty', 'yearly', 'formula', 'Yearly', settings: ['expression' => '{pay} * 12', 'returns' => 'number', 'decimals' => 2]);
        self::assertStringContainsString('sum.yearly', $this->source($this->client->request('GET', '/admin/dashboards/new?from=object:empty')));
        $this->metadata->restrictField('empty', 'pay', FieldRestriction::Read);
        $source = $this->source($this->client->request('GET', '/admin/dashboards/new?from=object:empty'));
        self::assertStringNotContainsString('pay', $source);
        self::assertStringNotContainsString('yearly', $source);
    }

    public function testOnlyFromWhatThereIs(): void
    {
        foreach (['object:car', 'form:deal', 'deal', 'view:deal', 'object:'] as $from) {
            $this->client->request('GET', '/admin/dashboards/new', ['from' => $from]);
            self::assertResponseStatusCodeSame(404, $from);
        }
        $crawler = $this->client->request('GET', '/admin/dashboards/new');
        self::assertSame(['', 'object:customer', 'object:deal', 'object:line'], $crawler->filter('#dashboard-from option')->extract(['value']));
        self::assertSame("label: ''\ntiles: []\n", $this->source($crawler));
    }

    private function proposed(Crawler $crawler): mixed
    {
        self::assertResponseIsSuccessful();

        return DashboardYaml::parse($this->source($crawler));
    }

    private function source(Crawler $crawler): string
    {
        return $crawler->filter('textarea[name="dashboard[definition]"]')->text(normalizeWhitespace: false);
    }
}
