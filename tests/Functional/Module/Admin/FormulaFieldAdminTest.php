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
 * A formula field from the admin: created, checked on the first records, changed; then shown,
 * never typed, in the record's form, and in the grid.
 */
final class FormulaFieldAdminTest extends WebTestCase
{
    use SignsIn;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::signInAsSuperAdmin($this->client);
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('line', 'Line', 'Lines');
        $metadata->createField('line', 'product', 'text', 'Product');
        $metadata->createField('line', 'price', 'number', 'Price', settings: ['decimals' => 2]);
        $metadata->createField('line', 'quantity', 'number', 'Quantity');
    }

    public function testTheAdminChecksThenCreatesAFormula(): void
    {
        $records = self::getContainer()->get(RecordManagerInterface::class);
        $tea = $records->create(new RecordInput('line', ['product' => 'Tea', 'price' => '2.50', 'quantity' => 4]));
        $records->create(new RecordInput('line', ['product' => 'Cake', 'price' => '3', 'quantity' => 1]));

        $this->client->request('GET', '/admin/objects/line/fields/new/formula');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('textarea[name="field[settings][expression]"].md-code-input');
        // Turbo refuses a page answering a form with a 200: the browser would show nothing.
        self::assertSelectorExists('button[name="check"][data-turbo="false"]');
        $values = ['field[name]' => 'amount', 'field[label]' => 'Amount', 'field[settings][expression]' => '{price} * {qty}', 'field[settings][returns]' => 'number', 'field[settings][decimals]' => '2'];

        // Checked: the error, where it is; nothing created.
        $this->client->submitForm('Check', $values);
        self::assertSelectorTextContains('.md-formula-check', 'Unknown field "qty" at 1:11.');
        self::assertFalse(self::getContainer()->get(MetadataRegistryInterface::class)->getObject('line')->hasField('amount'));

        $this->client->submitForm('Check', ['field[settings][expression]' => '{price} * {quantity}'] + $values);
        self::assertSelectorTextContains('.md-formula-check', 'For the first 2 record(s):');
        self::assertSame(['10.00', '3.00'], $this->client->getCrawler()->filter('.md-formula-check__values code')->each(static fn ($code): string => $code->text()));

        $this->client->submitForm('Create', ['field[settings][expression]' => '{price} * {quantity}'] + $values);
        self::assertResponseRedirects();
        $field = self::getContainer()->get(MetadataRegistryInterface::class)->getObject('line')->field('amount');
        self::assertSame('{price} * {quantity}', $field->settings['expression']);

        // Changed on its page: checked, then saved.
        $crawler = $this->client->request('GET', '/admin/objects/line/fields/amount?tab=settings');
        self::assertSelectorExists('button[name="check"][data-turbo="false"]');
        $this->client->submit($crawler->selectButton('Check')->form(['field_settings[settings][expression]' => '{price} * {quantity} * 2']));
        self::assertSame(['20.00', '6.00'], $this->client->getCrawler()->filter('.md-formula-check__values code')->each(static fn ($code): string => $code->text()));
        $this->client->submit($this->client->getCrawler()->selectButton('Save settings')->form(['field_settings[settings][expression]' => '{price} * {quantity} * 2']));
        self::assertResponseRedirects('/admin/objects/line/fields/amount?tab=settings', 303);

        // The grid shows it; the record's form shows it, disabled, and saves without it.
        $this->client->request('GET', '/o/line', ['sort' => 'product']);
        self::assertSame(['6.00', '20.00'], $this->client->getCrawler()->filter('#gv-tbody-record_line td[data-col-key="amount"]')->each(static fn ($cell): string => trim($cell->text())));
        $crawler = $this->client->request('GET', \sprintf('/o/line/%s/edit', $tea->id));
        self::assertSelectorExists('input[name="record[amount]"][disabled]');
        $this->client->submit($crawler->selectButton('Save')->form(['record[quantity]' => '5']));
        self::assertResponseRedirects();
        $this->client->request('GET', \sprintf('/o/line/%s/edit', $tea->id));
        self::assertSame('25', $this->client->getCrawler()->filter('input[name="record[amount]"]')->attr('value'));
    }

    public function testAFormulaThatDoesNotFitIsRefusedOnCreation(): void
    {
        $this->client->request('GET', '/admin/objects/line/fields/new/formula');
        $this->client->submitForm('Create', [
            'field[name]' => 'title',
            'field[label]' => 'Title',
            'field[settings][expression]' => '{product} & {price}',
            'field[settings][returns]' => 'text',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form[name="field"]', '"&" needs a text, not a number, at 1:13.');
    }
}
