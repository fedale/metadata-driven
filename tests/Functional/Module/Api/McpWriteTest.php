<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Api;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Api\Application\ApiKeyManager;
use App\Module\Api\Application\Mcp\McpSwitch;
use App\Module\Api\Domain\ApiKeyScope;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Module\Workflow\Application\WorkflowManager;
use App\Module\Workflow\Domain\Model\Workflow;
use App\Tests\Support\SignsIn;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Writing through the MCP server (phase 2 of docs/internal/mcp-plan.md, docs/mcp.md): records
 * created, changed, moved along their status, deleted, and manual workflows run, as the caller
 * may, the history's path mcp.
 *
 * Employees, their salary restricted for writing, a status; departments deleted with their
 * employees (cascade); notes holding on to their employee (restrict). The writer role writes
 * employees, creates and deletes departments, reads notes.
 */
final class McpWriteTest extends WebTestCase
{
    use SignsIn;

    private const string MEMBER = 'ada@example.com';

    private KernelBrowser $client;

    private string $token;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $limits = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $limits);
        $limits->clear();
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('department', 'Department', 'Departments');
        $metadata->createField('department', 'name', 'text', 'Name', required: true);
        $metadata->createObject('employee', 'Employee', 'Employees');
        $metadata->createField('employee', 'name', 'text', 'Name', required: true);
        $metadata->createField('employee', 'salary', 'number', 'Salary');
        $metadata->createField('employee', 'department', 'relation', 'Department', settings: ['target' => 'department', 'onDelete' => 'cascade']);
        $metadata->createField('employee', 'state', 'status', 'State', settings: [
            'states' => [['value' => 'draft', 'label' => 'Draft'], ['value' => 'hired', 'label' => 'Hired']],
            'transitions' => [
                ['name' => 'hire', 'label' => 'Hire', 'from' => ['draft'], 'to' => 'hired', 'roles' => []],
            ],
        ]);
        $metadata->restrictField('employee', 'salary', FieldRestriction::Write);
        $metadata->createObject('note', 'Note', 'Notes');
        $metadata->createField('note', 'text', 'text', 'Text');
        $metadata->createField('note', 'employee', 'relation', 'Employee', settings: ['target' => 'employee', 'onDelete' => 'restrict']);

        $container = self::getContainer();
        $container->get(PermissionSynchronizer::class)->syncAll();
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_WRITER', 'Writer', [
            ...array_map(static fn (RecordAction $action): string => Permissions::record('employee', $action), RecordAction::cases()),
            Permissions::record('department', RecordAction::Read),
            Permissions::record('department', RecordAction::Create),
            Permissions::record('department', RecordAction::Delete),
            Permissions::record('note', RecordAction::Read),
        ]);
        $key = $container->get(ApiKeyManager::class)->create('Assistant', 'ROLE_WRITER', null, null);
        $this->token = $key->token;
        $container->get(McpSwitch::class)->enable(true);
    }

    public function testTheWritingToolsSayWhatTheyDo(): void
    {
        $tools = array_column(self::list($this->rpc('tools/list', [])['tools']), null, 'name');
        $hints = [];
        foreach (['create_record', 'update_record', 'transition_record', 'delete_record', 'run_workflow', 'list_workflows'] as $name) {
            $annotations = self::map(self::map($tools[$name] ?? null)['annotations']);
            $hints[$name] = [$annotations['readOnlyHint'], $annotations['destructiveHint']];
        }
        self::assertSame([
            'create_record' => [false, false],
            'update_record' => [false, true],
            'transition_record' => [false, true],
            'delete_record' => [false, true],
            'run_workflow' => [false, true],
            'list_workflows' => [true, false],
        ], $hints);
    }

    public function testCreateChangeMoveDelete(): void
    {
        $created = $this->tool('create_record', ['object' => 'employee', 'values' => ['name' => 'Ada', 'state' => 'draft']]);
        self::assertIsString($created['id']);
        $id = $created['id'];
        self::assertSame('Ada', self::map($created['values'])['name']);

        $changed = $this->tool('update_record', ['object' => 'employee', 'id' => $id, 'values' => ['name' => 'Ada Lovelace']]);
        self::assertSame('Ada Lovelace', self::map($changed['values'])['name']);

        $moved = $this->tool('transition_record', ['object' => 'employee', 'id' => $id, 'field' => 'state', 'transition' => 'hire']);
        self::assertSame('hired', self::map($moved['values'])['state']);
        // Not from where it is now.
        $this->toolError('transition_record', ['object' => 'employee', 'id' => $id, 'field' => 'state', 'transition' => 'hire']);

        // The history names the path and the key.
        $entries = self::list($this->tool('record_history', ['object' => 'employee', 'id' => $id])['entries']);
        self::assertCount(3, $entries);
        foreach ($entries as $entry) {
            self::assertSame(['mcp', 'Assistant'], [$entry['path'], $entry['pathLabel']]);
        }

        self::assertSame(['deleted' => true, 'object' => 'employee', 'id' => $id], $this->tool('delete_record', ['object' => 'employee', 'id' => $id]));
        self::assertNull(self::getContainer()->get(RecordFinderInterface::class)->find('employee', $id));
        $this->toolError('delete_record', ['object' => 'employee', 'id' => $id]);
    }

    public function testThePipelinesRefusalsAreTold(): void
    {
        self::assertStringContainsString('name:', $this->toolError('create_record', ['object' => 'employee', 'values' => ['name' => '']]));
        // Restricted for writing.
        self::assertStringContainsString('salary', $this->toolError('create_record', ['object' => 'employee', 'values' => ['name' => 'Ada', 'salary' => 10]]));
        // Not the key's to create.
        self::assertStringContainsString('You may not create', $this->toolError('create_record', ['object' => 'note', 'values' => ['text' => 'x']]));
        self::assertStringContainsString('arguments.values: required.', $this->toolError('create_record', ['object' => 'employee']));
        self::assertSame(0, self::getContainer()->get(RecordFinderInterface::class)->search('employee', [], null, false, 10)->total);
    }

    public function testADeleteThatCascadesOrIsHeldOn(): void
    {
        $sales = self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('department', ['name' => 'Sales']));
        $ada = $this->employee('Ada', $sales->id);
        self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('note', ['text' => 'Hi', 'employee' => $ada->id]));

        // A note holds on to Ada, even when her department goes.
        self::assertStringContainsString('still refer to it', $this->toolError('delete_record', ['object' => 'employee', 'id' => $ada->id]));
        $this->toolError('delete_record', ['object' => 'department', 'id' => $sales->id]);

        // Deleting Ops deletes its employees: the key may, it deletes employees.
        $ops = self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('department', ['name' => 'Ops']));
        $grace = $this->employee('Grace', $ops->id);
        $this->tool('delete_record', ['object' => 'department', 'id' => $ops->id]);
        self::assertNull(self::getContainer()->get(RecordFinderInterface::class)->find('employee', $grace->id));
    }

    public function testAReadOnlyTokenWritesNothing(): void
    {
        self::createUser(self::MEMBER);
        foreach (['ROLE_WRITER', Permissions::API_TOKENS] as $item) {
            self::getContainer()->get(RbacManagerInterface::class)->assign(self::MEMBER, $item);
        }
        $this->token = self::getContainer()->get(ApiKeyManager::class)->createPersonal('Reader', self::MEMBER, ApiKeyScope::Read, 30)->token;
        self::assertStringContainsString('may only read', $this->toolError('create_record', ['object' => 'employee', 'values' => ['name' => 'Ada']]));
        self::assertSame([], self::list($this->tool('search_records', ['object' => 'employee'])['records']));

        // Written with a token of the write scope, the member is the author.
        $this->token = self::getContainer()->get(ApiKeyManager::class)->createPersonal('Writer', self::MEMBER, ApiKeyScope::Write, 30)->token;
        $created = $this->tool('create_record', ['object' => 'employee', 'values' => ['name' => 'Ada']]);
        $entry = self::list($this->tool('record_history', ['object' => 'employee', 'id' => self::scalar($created['id'])])['entries'])[0];
        self::assertSame([self::MEMBER, 'mcp', 'Writer'], [$entry['actor'], $entry['path'], $entry['pathLabel']]);
    }

    public function testAManualWorkflow(): void
    {
        $workflow = $this->activate('Raise', <<<'YAML'
            trigger:
              on: manual
              object: employee
              label: Rename
              form: [{ name: name, label: New name, type: text, required: true }]
            steps:
              - { key: rename, type: update_record, object: employee, id: '{{ $trigger.record.id }}', values: { name: '{{ $trigger.input.name }}' } }
            YAML);
        $id = $workflow->getId()->toRfc4122();
        $ada = $this->employee('Ada');

        // Not the key's to run.
        self::assertSame([], self::list($this->tool('list_workflows', ['object' => 'employee'])['workflows']));
        self::assertStringContainsString('may not run', $this->toolError('run_workflow', ['workflow' => $id, 'record' => $ada->id, 'answers' => ['name' => 'Grace']]));

        self::getContainer()->get(WorkspaceRolesInterface::class)->createRole('ROLE_RUNNER', 'Runner', [
            ...array_map(static fn (RecordAction $action): string => Permissions::record('employee', $action), RecordAction::cases()),
            Permissions::workflowRun($id),
        ]);
        $this->token = self::getContainer()->get(ApiKeyManager::class)->create('Runner', 'ROLE_RUNNER', null, null)->token;
        $workflows = self::list($this->tool('list_workflows', ['object' => 'employee'])['workflows']);
        self::assertSame([$id], array_column($workflows, 'id'));
        self::assertSame('Rename', $workflows[0]['label']);
        self::assertSame([['name' => 'name', 'label' => 'New name', 'type' => 'text', 'required' => true]], $workflows[0]['inputs']);

        self::assertStringContainsString('name: Required.', $this->toolError('run_workflow', ['workflow' => $id, 'record' => $ada->id]));
        $runs = self::list($this->tool('run_workflow', ['workflow' => $id, 'record' => $ada->id, 'answers' => ['name' => 'Grace']])['runs']);
        self::assertSame('completed', $runs[0]['status']);
        self::assertSame('Grace', self::getContainer()->get(RecordFinderInterface::class)->find('employee', $ada->id)?->values['name']);
        $this->toolError('run_workflow', ['workflow' => 'nothing', 'record' => $ada->id]);
    }

    private function employee(string $name, ?string $department = null): RecordOutput
    {
        return self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('employee', ['name' => $name, 'department' => $department, 'state' => 'draft']));
    }

    private function activate(string $name, string $yaml): Workflow
    {
        self::createUser('admin@example.com');
        self::getContainer()->get(RbacManagerInterface::class)->assign('admin@example.com', Permissions::SUPER_ADMIN_ROLE);
        $user = self::getContainer()->get(UserProvider::class)->loadUserByIdentifier('admin@example.com');
        $tokens = self::getContainer()->get(TokenStorageInterface::class);
        $tokens->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        $manager = self::getContainer()->get(WorkflowManager::class);
        $workflow = $manager->create($name, null, $yaml);
        $manager->activate($workflow);
        $tokens->setToken(null);

        return $workflow;
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function rpc(string $method, array $params): array
    {
        $this->client->request('POST', '/mcp', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
            'CONTENT_TYPE' => 'application/json',
        ], content: json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params], \JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $answer = self::map(json_decode((string) $this->client->getResponse()->getContent(), true));
        self::assertArrayHasKey('result', $answer, (string) $this->client->getResponse()->getContent());

        return self::map($answer['result']);
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function tool(string $name, array $arguments): array
    {
        $result = $this->rpc('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        self::assertFalse($result['isError'], json_encode($result, \JSON_THROW_ON_ERROR));

        return self::map($result['structuredContent']);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function toolError(string $name, array $arguments): string
    {
        $result = $this->rpc('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        self::assertTrue($result['isError'], json_encode($result, \JSON_THROW_ON_ERROR));

        return (string) self::scalar(self::list($result['content'])[0]['text']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        self::assertIsArray($value);
        $members = [];
        foreach ($value as $name => $item) {
            $members[(string) $name] = $item;
        }

        return $members;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function list(mixed $value): array
    {
        self::assertIsArray($value);

        return array_values(array_map(self::map(...), $value));
    }

    private static function scalar(mixed $value): string|int|float|bool|null
    {
        self::assertTrue(null === $value || \is_scalar($value));

        return $value;
    }
}
