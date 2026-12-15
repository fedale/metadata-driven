<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Api;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Api\Application\ApiKeyManager;
use App\Module\FieldType\Contract\Dto\FileUpload;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\RecordManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Reading over the REST API (phase 1 of docs/internal/rest-api-plan.md): the model, a page of
 * records (filters, the search, a sort, the cursor), a record, its history, its files; as the
 * key's role may read them.
 *
 * Employees, readable by the key's role, their salary restricted for reading; departments and
 * their labels not readable; skills readable.
 */
final class RecordApiTest extends WebTestCase
{
    private const string PDF = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n1 0 obj << /Type /Catalog >> endobj\n";

    private KernelBrowser $client;

    private string $token;

    /** @var list<string> */
    private array $paths = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // The test storage is in memory: a new kernel per request would lose the stored bytes.
        $this->client->disableReboot();
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('department', 'Department', 'Departments');
        $metadata->createField('department', 'name', 'text', 'Name', required: true);
        $metadata->createObject('skill', 'Skill', 'Skills');
        $metadata->createField('skill', 'name', 'text', 'Name', required: true);
        $metadata->createObject('employee', 'Employee', 'Employees');
        $metadata->createField('employee', 'name', 'text', 'Name', required: true);
        $metadata->createField('employee', 'salary', 'number', 'Salary');
        $metadata->createField('employee', 'rate', 'number', 'Rate', settings: ['decimals' => 2]);
        $metadata->createField('employee', 'active', 'boolean', 'Active');
        $metadata->createField('employee', 'hired', 'date', 'Hired');
        $metadata->createField('employee', 'meeting', 'date', 'Meeting', settings: ['includeTime' => true]);
        $metadata->createField('employee', 'starts', 'time', 'Starts');
        $metadata->createField('employee', 'level', 'select', 'Level', settings: ['options' => [['value' => 'junior', 'label' => 'Junior'], ['value' => 'senior', 'label' => 'Senior']]]);
        $metadata->createField('employee', 'labels', 'tags', 'Labels');
        $metadata->createField('employee', 'department', 'relation', 'Department', settings: ['target' => 'department', 'onDelete' => 'set_null']);
        $metadata->createField('employee', 'skills', 'many_to_many', 'Skills', settings: ['target' => 'skill']);
        $metadata->createField('employee', 'contract', 'file', 'Contract');
        $metadata->createField('employee', 'secret', 'password', 'Secret');
        $metadata->restrictField('employee', 'salary', FieldRestriction::Read);

        $container = self::getContainer();
        $container->get(PermissionSynchronizer::class)->syncAll();
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_READER', null, [
            Permissions::record('employee', RecordAction::Read),
            Permissions::record('skill', RecordAction::Read),
        ]);
        $this->token = $container->get(ApiKeyManager::class)->create('Reader', 'ROLE_READER', null, null)->token;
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

    public function testTheModel(): void
    {
        $objects = $this->get('/api/v1/objects');
        self::assertSame(['employee', 'skill'], array_column(self::list($objects['data']), 'name'));

        $employee = $this->get('/api/v1/objects/employee');
        self::assertSame('Employees', $employee['labelPlural']);
        $fields = array_column(self::list($employee['fields']), null, 'name');
        // The salary: not the key's to read.
        self::assertArrayNotHasKey('salary', $fields);
        self::assertSame(['name', 'rate', 'hired', 'meeting', 'starts', 'level', 'labels', 'department', 'skills', 'contract', 'secret', 'active', 'listed', 'visible'], array_keys($fields));
        self::assertSame('department', $fields['department']['target']);
        self::assertTrue($fields['secret']['writeOnly']);
        self::assertTrue($fields['name']['required']);
        // Reading only: the key's role writes nothing.
        self::assertFalse($fields['name']['writable']);

        $this->call('/api/v1/objects/department');
        self::assertResponseStatusCodeSame(403);
        $this->call('/api/v1/objects/nothing');
        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
    }

    public function testEachValueAsTheImportTakesIt(): void
    {
        $ada = $this->ada();

        $record = $this->get('/api/v1/objects/employee/records/'.$ada->id);
        self::assertSame($ada->id, $record['id']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d$/', (string) self::scalar($record['createdAt']));
        self::assertIsArray($record['values']);
        $values = $record['values'];
        self::assertSame('Ada', $values['name']);
        self::assertSame('12.50', $values['rate']);
        self::assertTrue($values['active']);
        self::assertSame('2026-03-01', $values['hired']);
        self::assertMatchesRegularExpression('/^2026-03-02T09:30:00[+-]\d\d:\d\d$/', (string) self::scalar($values['meeting']));
        self::assertSame('08:15', $values['starts']);
        self::assertSame('senior', $values['level']);
        self::assertSame(['math', 'poetry'], $values['labels']);
        self::assertSame($ada->values['department'], $values['department']);
        self::assertSame($ada->values['skills'], $values['skills']);
        self::assertIsArray($values['contract']);
        self::assertSame('contract.pdf', $values['contract']['name']);
        self::assertSame(\strlen(self::PDF), $values['contract']['size']);
        // Neither the restricted salary nor the password; no label of the department.
        self::assertArrayNotHasKey('salary', $values);
        self::assertArrayNotHasKey('secret', $values);
        self::assertStringNotContainsString('Sales', (string) $this->client->getResponse()->getContent());

        // Its file, with the key.
        self::assertIsString($values['contract']['url']);
        $this->call($values['contract']['url']);
        self::assertResponseIsSuccessful();
        self::assertSame(self::PDF, $this->client->getInternalResponse()->getContent());

        $this->call('/api/v1/objects/employee/records/00000000-0000-7000-8000-000000000000');
        self::assertResponseStatusCodeSame(404);
    }

    public function testJunctionRowsForWhoeverReadsTheJunction(): void
    {
        $container = self::getContainer();
        $manager = $container->get(MetadataManagerInterface::class);
        $manager->createObject('person_skill', 'Person skill', 'Person skills');
        $manager->createField('person_skill', 'employee', 'relation', 'Employee', required: true, settings: ['target' => 'employee', 'onDelete' => 'cascade']);
        $manager->createField('person_skill', 'skill', 'relation', 'Skill', required: true, settings: ['target' => 'skill', 'onDelete' => 'cascade']);
        $manager->createField('person_skill', 'level', 'text', 'Level');
        $manager->addUniqueTogether('person_skill', ['employee', 'skill']);
        $manager->createField('employee', 'mastered', 'many_to_many', 'Mastered', settings: ['target' => 'skill', 'through' => 'person_skill', 'throughSource' => 'employee', 'throughTarget' => 'skill']);
        $records = $container->get(RecordManagerInterface::class);
        $ada = $records->create(new RecordInput('employee', ['name' => 'Ada']));
        $poetry = $records->create(new RecordInput('skill', ['name' => 'Poetry']));
        $records->create(new RecordInput('person_skill', ['employee' => $ada->id, 'skill' => $poetry->id, 'level' => 'expert']));
        $container->get(PermissionSynchronizer::class)->syncAll();

        $record = $this->get('/api/v1/objects/employee/records/'.$ada->id);
        self::assertIsArray($record['values']);
        self::assertSame([$poetry->id], $record['values']['mastered']);
        self::assertArrayNotHasKey('rows', $record);
        self::assertStringNotContainsString('expert', (string) $this->client->getResponse()->getContent());

        $container->get(WorkspaceRolesInterface::class)->setPermissions('ROLE_READER', [
            Permissions::record('employee', RecordAction::Read),
            Permissions::record('skill', RecordAction::Read),
            Permissions::record('person_skill', RecordAction::Read),
        ]);
        $record = $this->get('/api/v1/objects/employee/records/'.$ada->id);
        self::assertIsArray($record['rows']);
        $rows = self::list($record['rows']['mastered'] ?? null);
        self::assertIsArray($rows[0]['values'] ?? null);
        self::assertSame('expert', $rows[0]['values']['level']);
    }

    public function testAFileTheKeyMayNotReadIsNone(): void
    {
        $records = self::getContainer()->get(RecordManagerInterface::class);
        $records->create(new RecordInput('department', ['name' => 'Sales']));
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createField('department', 'charter', 'file', 'Charter');
        $hidden = $records->create(new RecordInput('department', ['name' => 'Legal', 'charter' => new FileUpload($this->file(self::PDF), 'charter.pdf')]));
        self::assertIsString($hidden->values['charter']);

        $this->call('/api/v1/files/'.$hidden->values['charter']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testFiltersSortAndSearch(): void
    {
        $this->ada();
        $records = self::getContainer()->get(RecordManagerInterface::class);
        $records->create(new RecordInput('employee', ['name' => 'Alan', 'rate' => '30', 'salary' => 1]));
        $records->create(new RecordInput('employee', ['name' => 'Grace', 'rate' => '20']));

        self::assertSame(['Ada', 'Alan'], $this->names('/api/v1/objects/employee/records', ['filter' => ['name' => ['starts_with' => 'a']]]));
        self::assertSame(['Alan', 'Grace'], $this->names('/api/v1/objects/employee/records', ['filter' => ['rate' => ['gte' => '20']], 'sort' => 'name']));
        self::assertSame(['Grace', 'Alan'], $this->names('/api/v1/objects/employee/records', ['filter' => ['name' => ['in' => 'Grace,Alan']], 'sort' => '-name']));
        self::assertSame(['Alan'], $this->names('/api/v1/objects/employee/records', ['filter' => ['name' => 'Alan']]));
        self::assertSame(['Ada'], $this->names('/api/v1/objects/employee/records', ['filter' => ['level' => ['not_empty' => '']]]));
        self::assertSame(['Grace'], $this->names('/api/v1/objects/employee/records', ['q' => 'grac']));
        // The department's label is not the key's to search.
        self::assertSame([], $this->names('/api/v1/objects/employee/records', ['q' => 'Sales']));

        // The salary: refused in a filter and a sort, as the answer would tell it.
        foreach ([['filter' => ['salary' => ['gt' => '0']]], ['sort' => 'salary'], ['filter' => ['name' => ['like' => 'A']]], ['filter' => ['rate' => ['gt' => 'many']]]] as $query) {
            $this->call('/api/v1/objects/employee/records', $query);
            self::assertResponseStatusCodeSame(400, (string) json_encode($query));
            self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        }
        $this->call('/api/v1/objects/employee/records', ['limit' => '500']);
        self::assertResponseStatusCodeSame(400);
        self::assertArrayHasKey('limit', self::list([$this->body()['errors'] ?? null])[0] ?? []);
    }

    public function testTheCursorHoldsAcrossWrites(): void
    {
        $records = self::getContainer()->get(RecordManagerInterface::class);
        $written = [];
        foreach (['E', 'B', 'D', 'A', 'C'] as $name) {
            $written[$name] = $records->create(new RecordInput('employee', ['name' => $name]));
        }

        foreach ([null => ['E', 'B', 'D', 'A', 'C'], 'name' => ['A', 'B', 'C', 'D', 'E'], '-name' => ['E', 'D', 'C', 'B', 'A']] as $sort => $order) {
            $query = ['limit' => '2'] + ('' === $sort ? [] : ['sort' => (string) $sort]);
            $first = $this->get('/api/v1/objects/employee/records', $query);
            self::assertIsArray($first['meta']);
            self::assertSame(5, $first['meta']['total']);
            $seen = array_column(array_column(self::list($first['data']), 'values'), 'name');
            self::assertSame(\array_slice($order, 0, 2), $seen);
            $next = $first['meta']['next'];
            while (\is_string($next)) {
                $page = $this->get('/api/v1/objects/employee/records', $query + ['after' => $next]);
                self::assertIsArray($page['meta']);
                array_push($seen, ...array_column(array_column(self::list($page['data']), 'values'), 'name'));
                $next = $page['meta']['next'];
            }
            self::assertSame($order, $seen, (string) $sort);
        }

        // Between two pages a record before the cursor goes, another comes after: nothing shifts.
        $first = $this->get('/api/v1/objects/employee/records', ['limit' => '2', 'sort' => 'name']);
        self::assertIsArray($first['meta']);
        $records->delete('employee', $written['A']->id);
        $records->create(new RecordInput('employee', ['name' => 'F']));
        $second = $this->get('/api/v1/objects/employee/records', ['limit' => '10', 'sort' => 'name', 'after' => (string) self::scalar($first['meta']['next'])]);
        self::assertSame(['C', 'D', 'E', 'F'], array_column(array_column(self::list($second['data']), 'values'), 'name'));

        // A cursor is the sort's it was given for.
        $this->call('/api/v1/objects/employee/records', ['sort' => '-name', 'after' => (string) self::scalar($first['meta']['next'])]);
        self::assertResponseStatusCodeSame(400);
        $this->call('/api/v1/objects/employee/records', ['after' => 'nonsense']);
        self::assertResponseStatusCodeSame(400);
        // Nor one of the client's making: a deleted record's id would tell where its value falls.
        $forged = rtrim(strtr(base64_encode((string) json_encode(['employee', $written['A']->id, 'name'])), '+/', '-_'), '=');
        $this->call('/api/v1/objects/employee/records', ['sort' => 'name', 'after' => $forged.'.'.explode('.', (string) self::scalar($first['meta']['next']))[1]]);
        self::assertResponseStatusCodeSame(400);
    }

    public function testTheCursorWithEmptyValues(): void
    {
        $records = self::getContainer()->get(RecordManagerInterface::class);
        foreach ([['A', '3'], ['B', null], ['C', '1'], ['D', null], ['E', '3']] as [$name, $rate]) {
            $records->create(new RecordInput('employee', ['name' => $name, 'rate' => $rate]));
        }

        // Going up, no value comes last; going down, first; then by creation.
        foreach (['rate' => ['C', 'A', 'E', 'B', 'D'], '-rate' => ['B', 'D', 'A', 'E', 'C']] as $sort => $order) {
            $seen = [];
            $next = null;
            do {
                $page = $this->get('/api/v1/objects/employee/records', ['limit' => '1', 'sort' => $sort] + (null === $next ? [] : ['after' => $next]));
                self::assertIsArray($page['meta']);
                array_push($seen, ...array_column(array_column(self::list($page['data']), 'values'), 'name'));
                $next = $page['meta']['next'];
            } while (\is_string($next));
            self::assertSame($order, $seen, $sort);
        }
    }

    public function testTheHistory(): void
    {
        $ada = $this->ada();
        $records = self::getContainer()->get(RecordManagerInterface::class);
        $records->update($ada->id, new RecordInput('employee', ['salary' => 4000]));
        $records->update($ada->id, new RecordInput('employee', ['name' => 'Ada Lovelace', 'department' => null]));

        $history = $this->get('/api/v1/objects/employee/records/'.$ada->id.'/history');
        $entries = self::list($history['data']);
        // The salary's own update: left out.
        self::assertSame(['update', 'create'], array_column($entries, 'action'));
        $changes = array_column(self::list($entries[0]['changes']), null, 'field');
        self::assertSame(['name', 'department'], array_keys($changes));
        self::assertSame(['kind' => 'change', 'old' => ['kind' => 'text', 'value' => 'Ada'], 'new' => ['kind' => 'text', 'value' => 'Ada Lovelace']], array_intersect_key($changes['name'], ['kind' => 0, 'old' => 0, 'new' => 0]));
        // A department the key may not read: unnamed.
        self::assertSame(['kind' => 'hidden', 'value' => null], $changes['department']['old']);
        self::assertStringNotContainsString('Sales', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('4000', (string) $this->client->getResponse()->getContent());

        $page = $this->get('/api/v1/objects/employee/records/'.$ada->id.'/history', ['limit' => '1']);
        self::assertIsArray($page['meta']);
        self::assertSame(1, $page['meta']['next']);
    }

    private function ada(): RecordOutput
    {
        $records = self::getContainer()->get(RecordManagerInterface::class);
        $sales = $records->create(new RecordInput('department', ['name' => 'Sales']));
        $poetry = $records->create(new RecordInput('skill', ['name' => 'Poetry']));

        return $records->create(new RecordInput('employee', [
            'name' => 'Ada',
            'salary' => 3000,
            'rate' => '12.5',
            'active' => true,
            'hired' => '2026-03-01',
            'meeting' => '2026-03-02 09:30',
            'starts' => '08:15',
            'level' => 'senior',
            'labels' => ['math', 'poetry'],
            'department' => $sales->id,
            'skills' => [$poetry->id],
            'contract' => new FileUpload($this->file(self::PDF), 'contract.pdf'),
            'secret' => 'correct horse battery staple',
        ]));
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return list<mixed>
     */
    private function names(string $path, array $query): array
    {
        return array_column(array_column(self::list($this->get($path, $query)['data']), 'values'), 'name');
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private function get(string $path, array $query = []): array
    {
        $this->call($path, $query);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        return $this->body();
    }

    /**
     * @param array<string, mixed> $query
     */
    private function call(string $path, array $query = []): void
    {
        $this->client->request('GET', $path, $query, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);
    }

    /**
     * @return array<string, mixed>
     */
    private function body(): array
    {
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        $members = [];
        foreach ($body as $name => $value) {
            $members[(string) $name] = $value;
        }

        return $members;
    }

    /**
     * @return list<array<mixed>>
     */
    private static function list(mixed $value): array
    {
        self::assertIsArray($value);

        return array_values(array_filter($value, \is_array(...)));
    }

    private static function scalar(mixed $value): string|int|float|bool|null
    {
        self::assertTrue(null === $value || \is_scalar($value));

        return $value;
    }

    private function file(string $content): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'md-file-');
        file_put_contents($path, $content);

        return $this->paths[] = $path;
    }
}
