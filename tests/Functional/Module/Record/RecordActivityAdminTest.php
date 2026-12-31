<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Record;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\FieldAction;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\Policy\RecordPolicy;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Rule\Contract\RuleJson;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The workspace's history and the console's (phase 3 of docs/internal/audit-timeline-plan.md):
 * /admin/history behind admin.history, as its reader may read it, and record:history.
 *
 * Employees with a salary restricted for reading, in departments deleted with set_null.
 */
final class RecordActivityAdminTest extends WebTestCase
{
    use SignsIn;

    private KernelBrowser $client;

    private RecordOutput $ada;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('department', 'Department', 'Departments');
        $metadata->createField('department', 'name', 'text', 'Name', required: true);
        $metadata->createObject('employee', 'Employee', 'Employees');
        $metadata->createField('employee', 'name', 'text', 'Name', required: true);
        $metadata->createField('employee', 'salary', 'number', 'Salary');
        $metadata->createField('employee', 'department', 'relation', 'Department', settings: ['target' => 'department', 'onDelete' => 'set_null', 'inverseName' => 'employees', 'inverseLabel' => 'Employees']);
        $records = self::getContainer()->get(RecordManagerInterface::class);
        $sales = $records->create(new RecordInput('department', ['name' => 'Sales']));
        $this->ada = $records->create(new RecordInput('employee', ['name' => 'Ada', 'salary' => 3123, 'department' => $sales->id]));
        $records->update($this->ada->id, new RecordInput('employee', ['salary' => 4567]));
        $records->update($this->ada->id, new RecordInput('employee', ['name' => 'Ada Lovelace', 'salary' => 5678]));
        $records->delete('department', $sales->id);
        $metadata->restrictField('employee', 'salary', FieldRestriction::Read);
    }

    public function testListsWhatTheReaderMayRead(): void
    {
        self::signIn($this->client, 'auditor@example.com', [Permissions::HISTORY, Permissions::record('employee', RecordAction::Read)]);

        $crawler = $this->client->request('GET', '/admin/history');
        self::assertResponseIsSuccessful();
        $rows = $crawler->filter('tbody tr')->each(static fn ($row): string => $row->text());
        // The department's lines, the salary's own update: left out. Newest first.
        self::assertCount(3, $rows, implode("\n", $rows));
        self::assertStringContainsString('Department', $rows[0]);
        self::assertStringContainsString('a record you may not see', $rows[0]);
        self::assertStringNotContainsString('Sales', implode("\n", $rows));
        self::assertStringContainsString('Name', $rows[1]);
        self::assertStringNotContainsString('Salary', $rows[1]);
        self::assertStringContainsString('Created', $rows[2]);
        // The grid sorts by time, newest first, as its header says (a sort the bundle knows: not SORT_DESC).
        self::assertSelectorExists('th[data-col-key="at"].sorted--desc');
        // Nor do a search and a filter on the hidden label find it.
        self::assertSame([], $this->rows(['pathLabel' => 'Sales']));
        self::assertSame([], $this->rows(['_q' => 'Sales']));
        // Each line leads to its record's history, named by its label.
        self::assertSame(\sprintf('/o/employee/%s/history', $this->ada->id), $crawler->filter('tbody tr')->eq(1)->selectLink('Ada Lovelace')->attr('href'));
    }

    public function testFiltersByObjectAndPath(): void
    {
        self::signIn($this->client, 'auditor@example.com', [
            Permissions::HISTORY,
            Permissions::record('employee', RecordAction::Read),
            Permissions::record('department', RecordAction::Read),
            Permissions::field('employee', 'salary', FieldAction::Read),
        ]);

        $crawler = $this->client->request('GET', '/admin/history', ['fedaleForm' => ['object' => 'department']]);
        self::assertCount(2, $crawler->filter('tbody tr'));
        $crawler = $this->client->request('GET', '/admin/history', ['fedaleForm' => ['path' => 'cascade']]);
        $rows = $crawler->filter('tbody tr')->each(static fn ($row): string => $row->text());
        self::assertCount(1, $rows);
        self::assertStringContainsString('Sales', $rows[0]);
        $crawler = $this->client->request('GET', '/admin/history', ['fedaleForm' => ['object' => 'employee']]);
        self::assertCount(4, $crawler->filter('tbody tr'));
        // Whoever may read the department finds its label.
        self::assertCount(1, $this->rows(['_q' => 'Sales']));
        self::assertCount(1, $this->rows(['pathLabel' => 'Sales']));
    }

    public function testADeletedRecordOutOfTheRowsOfTheRoleIsNotNamed(): void
    {
        $container = self::getContainer();
        $records = $container->get(RecordManagerInterface::class);
        $support = $records->create(new RecordInput('department', ['name' => 'Support']))->id;
        $bruno = $records->create(new RecordInput('employee', ['name' => 'Bruno', 'department' => $support]))->id;
        $records->delete('department', $support);
        $container->get(PermissionSynchronizer::class)->syncAll();
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_AUDITOR', null, []);
        $container->get(RecordPoliciesInterface::class)->save(new RecordPolicy('ROLE_AUDITOR', 'department', RecordAction::Read, RuleJson::decodeString('{"field":"name","op":"neq","value":"Sales"}')));
        self::signIn($this->client, 'auditor@example.com', ['ROLE_AUDITOR', Permissions::HISTORY, Permissions::record('employee', RecordAction::Read)]);

        $rows = implode("\n", $this->rows(['path' => 'cascade']));
        self::assertStringContainsString('Support', $rows);
        self::assertStringContainsString('a record you may not see', $rows);
        self::assertStringNotContainsString('Sales', $rows);
        self::assertSame([], $this->rows(['pathLabel' => 'Sales']));
        self::assertSame([], $this->rows(['_q' => 'Sales']));
        self::assertCount(1, $this->rows(['pathLabel' => 'Support']));
        // The same on each record's page.
        $this->client->request('GET', \sprintf('/o/employee/%s/history', $this->ada->id));
        self::assertStringNotContainsString('Sales', (string) $this->client->getResponse()->getContent());
        self::assertSelectorTextContains('.md-history', 'because a record you may not see was deleted');
        $this->client->request('GET', \sprintf('/o/employee/%s/history', $bruno));
        self::assertSelectorTextContains('.md-history', 'because Support was deleted');
    }

    public function testNeitherIsOneWhoseNameTheRoleMayNotRead(): void
    {
        $container = self::getContainer();
        $container->get(MetadataManagerInterface::class)->createField('department', 'floor', 'number', 'Floor');
        $container->get(PermissionSynchronizer::class)->syncAll();
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_AUDITOR', null, []);
        $container->get(RecordPoliciesInterface::class)->save(new RecordPolicy('ROLE_AUDITOR', 'department', RecordAction::Read, fields: ['floor']));
        self::signIn($this->client, 'auditor@example.com', ['ROLE_AUDITOR', Permissions::HISTORY, Permissions::record('employee', RecordAction::Read)]);

        self::assertSame([], $this->rows(['pathLabel' => 'Sales']));
        self::assertStringContainsString('a record you may not see', implode("\n", $this->rows(['path' => 'cascade'])));
        $this->client->request('GET', \sprintf('/o/employee/%s/history', $this->ada->id));
        self::assertSelectorTextContains('.md-history', 'because a record you may not see was deleted');
    }

    public function testNeitherIsOneBehindARelationTheReaderMayNotRead(): void
    {
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createField('employee', 'agency', 'relation', 'Agency', settings: ['target' => 'department', 'onDelete' => 'cascade']);
        $records = self::getContainer()->get(RecordManagerInterface::class);
        $agency = $records->create(new RecordInput('department', ['name' => 'Interim']))->id;
        $records->create(new RecordInput('employee', ['name' => 'Bruno', 'agency' => $agency]));
        $records->delete('department', $agency);
        $metadata->restrictField('employee', 'agency', FieldRestriction::Read);
        self::signIn($this->client, 'auditor@example.com', [Permissions::HISTORY, Permissions::record('employee', RecordAction::Read), Permissions::record('department', RecordAction::Read)]);

        self::assertSame([], $this->rows(['pathLabel' => 'Interim']));
        self::assertCount(1, $this->rows(['pathLabel' => 'Sales']));
        self::assertStringContainsString('a record you may not see', implode("\n", $this->rows(['path' => 'cascade'])));
    }

    public function testNeedsItsPermission(): void
    {
        self::signIn($this->client, 'clerk@example.com', [Permissions::record('employee', RecordAction::Read)]);

        $this->client->request('GET', '/admin/history');
        self::assertResponseStatusCodeSame(403);
        $crawler = $this->client->request('GET', '/');
        self::assertCount(0, $crawler->filter('a[href="/admin/history"]'));
    }

    public function testTheConsolePrintsEveryField(): void
    {
        $tester = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('record:history'));

        $tester->execute(['object' => 'employee', 'id' => $this->ada->id]);
        $tester->assertCommandIsSuccessful();
        $display = $tester->getDisplay();
        self::assertStringContainsString('Name: Ada -> Ada Lovelace', $display);
        self::assertStringContainsString('Salary: 4567 -> 5678', $display);
        self::assertStringContainsString('cascade', $display);

        $tester->execute(['object' => 'nothing', 'id' => $this->ada->id]);
        self::assertSame(2, $tester->getStatusCode());
    }

    /**
     * The grid's rows for these filters ("_q": the search), the empty grid's message left out.
     *
     * @param array<string, string> $filters
     *
     * @return list<string>
     */
    private function rows(array $filters): array
    {
        $rows = $this->client->request('GET', '/admin/history', ['fedaleForm' => $filters])->filter('tbody tr')->each(static fn ($row): string => $row->text());

        return array_values(array_filter($rows, static fn (string $row): bool => 'No records found' !== $row));
    }
}
