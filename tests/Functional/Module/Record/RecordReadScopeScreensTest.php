<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Record;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\Policy\RecordPolicy;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\FieldType\Contract\Dto\FileUpload;
use App\Module\Metadata\Application\Command\CreateFieldCommand;
use App\Module\Metadata\Application\Command\CreateObjectCommand;
use App\Module\Metadata\Application\Handler\CreateFieldHandler;
use App\Module\Metadata\Application\Handler\CreateObjectHandler;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Rule\Contract\RuleJson;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The read policies on the pages: a role seeing the Oslo products only meets no other product,
 * in the grid, its export, a record's page and history, the history of every record, nor a file
 * another product holds. A record out of scope is not found, never forbidden: its existence isn't
 * told.
 */
final class RecordReadScopeScreensTest extends WebTestCase
{
    use SignsIn;

    private const string PDF = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n1 0 obj << /Type /Catalog >> endobj\n";

    private KernelBrowser $client;

    private RecordOutput $oslo;

    private RecordOutput $bergen;

    /** @var list<string> */
    private array $paths = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // The test storage is in memory: a new kernel per request would lose the stored bytes.
        $this->client->disableReboot();
        $container = self::getContainer();
        ($container->get(CreateObjectHandler::class))(new CreateObjectCommand('product', 'Product', 'Products'));
        $createField = $container->get(CreateFieldHandler::class);
        $createField(new CreateFieldCommand('product', 'name', 'text', 'Name', isRequired: true));
        $createField(new CreateFieldCommand('product', 'manual', 'file', 'Manual'));
        $records = $container->get(RecordManagerInterface::class);
        $this->oslo = $records->create(new RecordInput('product', ['name' => 'Oslo chair', 'manual' => new FileUpload($this->file(), 'oslo.pdf')]));
        $this->bergen = $records->create(new RecordInput('product', ['name' => 'Bergen table', 'manual' => new FileUpload($this->file(), 'bergen.pdf')]));

        $container->get(PermissionSynchronizer::class)->syncAll();
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_OSLO', null, [Permissions::HISTORY]);
        $container->get(RecordPoliciesInterface::class)->save(new RecordPolicy('ROLE_OSLO', 'product', RecordAction::Read, RuleJson::decodeString('{"field":"name","op":"starts_with","value":"Oslo"}')));
        self::signIn($this->client, 'clerk@example.com', ['ROLE_OSLO']);
    }

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    public function testTheGridAndItsExportListTheRowsInScope(): void
    {
        $crawler = $this->client->request('GET', '/o/product');
        self::assertResponseIsSuccessful();
        $grid = $crawler->filter('tbody')->text();
        self::assertStringContainsString('Oslo chair', $grid);
        self::assertStringNotContainsString('Bergen table', $grid);

        $this->client->request('GET', '/o/product/export', ['format' => 'csv', 'cols' => 'name']);
        self::assertResponseIsSuccessful();
        $csv = (string) $this->client->getInternalResponse()->getContent();
        self::assertStringContainsString('Oslo chair', $csv);
        self::assertStringNotContainsString('Bergen table', $csv);
    }

    public function testARecordOutOfScopeIsNotFound(): void
    {
        $this->client->request('GET', \sprintf('/o/product/%s/edit', $this->oslo->id));
        self::assertResponseIsSuccessful();

        foreach (['edit', 'history'] as $page) {
            $this->client->request('GET', \sprintf('/o/product/%s/%s', $this->bergen->id, $page));
            self::assertResponseStatusCodeSame(404, $page);
        }
    }

    public function testTheHistoryOfEveryRecordLeavesTheOthersOut(): void
    {
        $crawler = $this->client->request('GET', '/admin/history');
        self::assertResponseIsSuccessful();
        $rows = $crawler->filter('tbody tr')->each(static fn ($row): string => $row->text());
        self::assertCount(1, $rows, implode("\n", $rows));
        self::assertStringContainsString('Oslo chair', $rows[0]);
    }

    public function testAFileIsDownloadedThroughARecordInScopeOnly(): void
    {
        $this->client->request('GET', '/files/'.$this->manualOf($this->oslo));
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/files/'.$this->manualOf($this->bergen));
        self::assertResponseStatusCodeSame(404);
    }

    private function manualOf(RecordOutput $product): string
    {
        $id = $product->get('manual');
        self::assertIsString($id);

        return $id;
    }

    private function file(): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'md-file-');
        file_put_contents($path, self::PDF);

        return $this->paths[] = $path;
    }
}
