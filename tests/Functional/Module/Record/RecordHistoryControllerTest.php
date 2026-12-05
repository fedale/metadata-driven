<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Record;

use App\Module\Access\Contract\FieldAction;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A record's History (phase 2 of docs/internal/audit-timeline-plan.md): its changes newest
 * first, paged, as its reader may see them today.
 *
 * Employees with a salary restricted for reading, in a department.
 */
final class RecordHistoryControllerTest extends WebTestCase
{
    use SignsIn;
    private const string URL = '/o/employee/%s/history';

    private KernelBrowser $client;

    private RecordManagerInterface $records;

    private RecordOutput $ada;

    private RecordOutput $sales;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('department', 'Department', 'Departments');
        $metadata->createField('department', 'name', 'text', 'Name', required: true);
        $metadata->createObject('employee', 'Employee', 'Employees');
        $metadata->createField('employee', 'name', 'text', 'Name', required: true);
        $metadata->createField('employee', 'salary', 'number', 'Salary');
        $metadata->createField('employee', 'active', 'boolean', 'Active');
        $metadata->createField('employee', 'department', 'relation', 'Department', settings: ['target' => 'department', 'onDelete' => 'set_null', 'inverseName' => 'employees', 'inverseLabel' => 'Employees']);
        $this->records = self::getContainer()->get(RecordManagerInterface::class);
        $this->sales = $sales = $this->records->create(new RecordInput('department', ['name' => 'Sales']));
        $this->ada = $this->records->create(new RecordInput('employee', ['name' => 'Ada', 'salary' => 3123, 'department' => $sales->id]));
        $this->records->update($this->ada->id, new RecordInput('employee', ['salary' => 4567]));
        $this->records->update($this->ada->id, new RecordInput('employee', ['name' => 'Ada Lovelace', 'salary' => 5678, 'active' => true]));
        // Restricted after the changes: the history follows today's rights.
        $metadata->restrictField('employee', 'salary', FieldRestriction::Read);
    }

    public function testShowsTheChangesTheReaderMayRead(): void
    {
        self::signIn($this->client, 'clerk@example.com', [Permissions::record('employee', RecordAction::Read)]);

        $crawler = $this->client->request('GET', \sprintf(self::URL, $this->ada->id));
        self::assertResponseIsSuccessful();
        // The update of the salary alone is left out whole; the other leaves the salary out.
        self::assertSame(['Changed', 'Created'], $crawler->filter('.md-history__head strong')->each(static fn ($node): string => $node->text()));
        $changed = $crawler->filter('.md-history__entry')->eq(0);
        self::assertSame(['Name', 'Active'], $changed->filter('dt')->each(static fn ($node): string => $node->text()));
        self::assertSame(['Ada → Ada Lovelace', 'empty → Yes'], $changed->filter('dd')->each(static fn ($node): string => $node->text()));
        $content = (string) $this->client->getResponse()->getContent();
        foreach (['3123', '4567', '5678', '3,123', '5.678'] as $salary) {
            self::assertStringNotContainsString($salary, $content);
        }
        // The department, an object the clerk may not read: not by its name.
        self::assertStringNotContainsString('Sales', $content);
        self::assertStringContainsString('a record you may not see', $content);
        self::assertStringContainsString('by the system', $content);
    }

    public function testWhoMayReadTheSalaryAndTheDepartmentSeesThem(): void
    {
        self::signIn($this->client, 'payroll@example.com', [
            Permissions::record('employee', RecordAction::Read),
            Permissions::record('department', RecordAction::Read),
            Permissions::field('employee', 'salary', FieldAction::Read),
        ]);

        $crawler = $this->client->request('GET', \sprintf(self::URL, $this->ada->id));
        self::assertSame(['Changed', 'Changed', 'Created'], $crawler->filter('.md-history__head strong')->each(static fn ($node): string => $node->text()));
        self::assertSame('Salary', $crawler->filter('.md-history__entry')->eq(1)->filter('dt')->text());
        self::assertStringContainsString('Sales', $crawler->filter('.md-history__entry')->eq(2)->text());
    }

    public function testTheRecordsPageLoadsItAndItIsPaged(): void
    {
        for ($i = 1; $i <= 22; ++$i) {
            $this->records->update($this->ada->id, new RecordInput('employee', ['name' => 'Ada '.$i]));
        }
        self::signIn($this->client, 'clerk@example.com', [Permissions::record('employee', RecordAction::Read)]);

        $crawler = $this->client->request('GET', \sprintf('/o/employee/%s/edit', $this->ada->id));
        self::assertSame(\sprintf(self::URL, $this->ada->id), $crawler->filter('turbo-frame#record-history-0')->attr('src'));

        $crawler = $this->client->request('GET', \sprintf(self::URL, $this->ada->id));
        self::assertCount(20, $crawler->filter('.md-history__entry'));
        self::assertSame('Ada 21 → Ada 22', $crawler->filter('.md-history__entry dd')->first()->text());
        // The next page starts after the last line read.
        $older = $crawler->filter('turbo-frame#record-history-20 a');
        self::assertSame(\sprintf(self::URL.'?offset=20', $this->ada->id), $older->attr('href'));

        $crawler = $this->client->click($older->link());
        // The update of the salary alone, among them, read past.
        self::assertSame(['Changed', 'Changed', 'Changed', 'Created'], $crawler->filter('turbo-frame#record-history-20 .md-history__head strong')->each(static fn ($node): string => $node->text()));
        self::assertCount(0, $crawler->filter('turbo-frame#record-history-20 turbo-frame'));
    }

    public function testADeleteElsewhereNamesItsRecordToWhoeverMayReadIt(): void
    {
        $this->records->delete('department', $this->sales->id);

        self::signIn($this->client, 'clerk@example.com', [Permissions::record('employee', RecordAction::Read)]);
        $crawler = $this->client->request('GET', \sprintf(self::URL, $this->ada->id));
        self::assertSame('because a record you may not see was deleted', $crawler->filter('.md-history__head .gv-muted')->first()->text());
        self::assertStringNotContainsString('Sales', (string) $this->client->getResponse()->getContent());

        self::signIn($this->client, 'hr@example.com', [Permissions::record('employee', RecordAction::Read), Permissions::record('department', RecordAction::Read)]);
        $crawler = $this->client->request('GET', \sprintf(self::URL, $this->ada->id));
        self::assertSame('because Sales was deleted', $crawler->filter('.md-history__head .gv-muted')->first()->text());
    }

    public function testWhoMayNotReadTheRecordsSeesNoHistory(): void
    {
        self::signIn($this->client, 'nobody@example.com');

        $this->client->request('GET', \sprintf(self::URL, $this->ada->id));
        self::assertResponseStatusCodeSame(403);
    }
}
