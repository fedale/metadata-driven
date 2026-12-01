<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Admin;

use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A rollup field from the admin, then in the grid (shown, sorted and filtered on its subquery) and
 * in the record's form (shown, never typed).
 */
final class RollupFieldAdminTest extends WebTestCase
{
    use SignsIn;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::signInAsSuperAdmin($this->client);
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('customer', 'Customer', 'Customers');
        $metadata->createField('customer', 'name', 'text', 'Name');
        $metadata->createObject('ticket', 'Ticket', 'Tickets');
        $metadata->createField('ticket', 'customer', 'relation', 'Customer', settings: ['target' => 'customer', 'inverseName' => 'tickets']);
        $metadata->createField('ticket', 'amount', 'number', 'Amount', settings: ['decimals' => 2]);
    }

    public function testTheAdminCreatesARollupShownSortedAndFilteredInTheGrid(): void
    {
        $this->client->request('GET', '/admin/objects/customer/fields/new/rollup');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Create', [
            'field[name]' => 'total',
            'field[label]' => 'Total',
            'field[settings][source]' => 'ticket.customer',
            'field[settings][function]' => 'sum',
            'field[settings][field]' => 'amount',
            'field[settings][where]' => 'amount > 1',
            'field[settings][returns]' => 'number',
            'field[settings][decimals]' => '2',
        ]);
        self::assertResponseRedirects();
        self::assertSame(['amount > 1'], self::getContainer()->get(MetadataRegistryInterface::class)->getObject('customer')->field('total')->settings['where']);

        $records = self::getContainer()->get(RecordManagerInterface::class);
        $acme = $records->create(new RecordInput('customer', ['name' => 'Acme']));
        $bolt = $records->create(new RecordInput('customer', ['name' => 'Bolt']));
        $records->create(new RecordInput('customer', ['name' => 'Calm']));
        foreach ([[$acme, '10'], [$acme, '5'], [$acme, '0.50'], [$bolt, '30']] as [$customer, $amount]) {
            $records->create(new RecordInput('ticket', ['customer' => $customer->id, 'amount' => $amount]));
        }

        // English formats: 1,234.56.
        $this->client->request('GET', '/o/customer', ['sort' => '-total']);
        self::assertResponseIsSuccessful();
        self::assertSame(['Bolt', 'Acme', 'Calm'], $this->cells('name'));
        self::assertSame(['30.00', '15.00', '0.00'], $this->cells('total'));

        $this->client->request('GET', '/o/customer', ['sort' => 'name', 'fedaleForm' => ['total' => ['from' => '10', 'to' => '']]]);
        self::assertSame(['Acme', 'Bolt'], $this->cells('name'));

        $crawler = $this->client->request('GET', \sprintf('/o/customer/%s/edit', $acme->id));
        self::assertSelectorExists('input[name="record[total]"][disabled]');
        $this->client->submit($crawler->selectButton('Save')->form(['record[name]' => 'Acme Ltd']));
        self::assertResponseRedirects();
    }

    public function testWhoMayNotReadTheRelatedRecordsSeesNoRollup(): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->createField('customer', 'total', 'rollup', 'Total', settings: ['source' => 'ticket.customer', 'function' => 'sum', 'field' => 'amount']);
        $records = self::getContainer()->get(RecordManagerInterface::class);
        $acme = $records->create(new RecordInput('customer', ['name' => 'Acme']));
        $records->create(new RecordInput('ticket', ['customer' => $acme->id, 'amount' => '42']));

        // Bea reads the customers, not their tickets: neither the sum nor a filter on it tells her.
        $this->client->getCookieJar()->clear();
        self::signIn($this->client, 'bea@example.com', ['record.customer.read']);
        $this->client->request('GET', '/o/customer');
        self::assertResponseIsSuccessful();
        self::assertSame([''], $this->cells('total'));
        $this->client->request('GET', '/o/customer', ['fedaleForm' => ['total' => ['from' => '40', 'to' => '']]]);
        self::assertSame([], $this->cells('name'));

        // Its page, read-only for her: the rollup empty.
        $crawler = $this->client->request('GET', \sprintf('/o/customer/%s/edit', $acme->id));
        self::assertResponseIsSuccessful();
        self::assertSame('', (string) $crawler->filter('input[name="record[total]"]')->attr('value'));
    }

    /**
     * @return list<string>
     */
    private function cells(string $column): array
    {
        return $this->client->getCrawler()
            ->filter(\sprintf('#gv-tbody-record_customer td[data-col-key="%s"]', $column))
            ->each(static fn ($cell): string => trim($cell->text()));
    }
}
