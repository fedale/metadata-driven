<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Record;

use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The Excel file of a grid read in Italian: the number fields are numbers, whatever the
 * separators on the page, and a text is never taken for a number or for a tag.
 */
final class RecordGridExcelExportTest extends WebTestCase
{
    use SignsIn;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ACCEPT_LANGUAGE', 'it');
        self::signInAsSuperAdmin($this->client);
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('shop', 'Shop', 'Shops');
        $metadata->createField('shop', 'name', 'text', 'Name');
        $metadata->createField('shop', 'zip', 'text', 'Zip');
        $metadata->createField('shop', 'seats', 'number', 'Seats');
        $metadata->createField('shop', 'amount', 'number', 'Amount', settings: ['decimals' => 2]);
        $metadata->saveView('shop', ViewKind::Grid, 'plain', 'columns: [name, zip, seats, amount]');
        $metadata->saveView('shop', ViewKind::Grid, 'drawn', "columns:\n  - { field: name }\n  - { field: seats, renderer: badge }");
        $records = self::getContainer()->get(RecordManagerInterface::class);
        $records->create(new RecordInput('shop', ['name' => 'a <b c', 'zip' => '00184', 'seats' => 1234, 'amount' => '5678.50']));
    }

    public function testTheNumberFieldsAreNumbersAndTheTextsStayAsTheyAre(): void
    {
        // The page writes them the Italian way.
        $this->client->request('GET', '/o/shop');
        self::assertSelectorTextSame('td[data-col-key="seats"]', '1.234');
        self::assertSelectorTextSame('td[data-col-key="amount"]', '5.678,50');

        self::assertSame(
            [['text', 'a <b c'], ['text', '00184'], ['number', '1234'], ['number', '5678.5']],
            $this->firstRow('/o/shop/export', 'name,zip,seats,amount'),
        );
    }

    /** What a view's renderer draws is what the file holds. */
    public function testANumberDrawnByARendererIsItsText(): void
    {
        self::assertSame([['text', 'a <b c'], ['text', '1.234']], $this->firstRow('/o/shop/grid/drawn/export', 'name,seats'));
    }

    /**
     * @return list<array{string, string}> the kind and the content of each cell under the header
     */
    private function firstRow(string $url, string $columns): array
    {
        $this->client->request('GET', $url, ['format' => 'xlsx', 'cols' => $columns]);
        self::assertResponseIsSuccessful();
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        self::assertIsString($path);
        file_put_contents($path, $this->client->getResponse()->getContent());
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $sheet = new \DOMDocument();
        $sheet->loadXML((string) $zip->getFromName('xl/worksheets/sheet1.xml'));
        $zip->close();
        unlink($path);
        $row = $sheet->getElementsByTagName('row')->item(1);
        self::assertInstanceOf(\DOMElement::class, $row);
        $cells = [];
        foreach ($row->getElementsByTagName('c') as $cell) {
            $cells[] = ['inlineStr' === $cell->getAttribute('t') ? 'text' : 'number', $cell->textContent];
        }

        return $cells;
    }
}
