<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Api;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\Policy\RecordPolicy;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Api\Application\ApiKeyManager;
use App\Module\Api\Application\Mcp\McpSwitch;
use App\Module\Api\Application\OAuth\OAuthApps;
use App\Module\Api\Domain\ApiKeyScope;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\Dto\KeyType;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\Rule\Contract\RuleJson;
use App\Tests\Support\SignsIn;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The MCP server (phase 1 of docs/internal/mcp-plan.md, docs/mcp.md), as an MCP client calls it:
 * the switch, the bearers, both eras of the protocol, the tools and the resources, as the caller
 * may read.
 *
 * Employees, readable by the reader role, their salary restricted for reading; departments not
 * readable.
 */
final class McpTest extends WebTestCase
{
    use SignsIn;

    private const string MEMBER = 'ada@example.com';

    private const string REDIRECT = 'https://app.example/callback';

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
        $metadata->createField('employee', 'level', 'select', 'Level', settings: ['options' => [['value' => 'junior', 'label' => 'Junior'], ['value' => 'senior', 'label' => 'Senior']]]);
        $metadata->restrictField('employee', 'salary', FieldRestriction::Read);
        $container = self::getContainer();
        $container->get(PermissionSynchronizer::class)->syncAll();
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_READER', 'Reader', [
            Permissions::record('employee', RecordAction::Read),
        ]);
        $this->token = $container->get(ApiKeyManager::class)->create('Assistant', 'ROLE_READER', null, null)->token;
    }

    public function testOffUntilAnAdminTurnsItOn(): void
    {
        $this->rpc('initialize', self::initialize());
        self::assertResponseStatusCodeSame(404);

        self::signIn($this->client, 'admin@example.com', [Permissions::API]);
        $crawler = $this->client->request('GET', '/admin/api-apps');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('The MCP server is off', $crawler->filter('#mcp-switch')->text());
        $this->client->submit($crawler->selectButton('Turn the MCP server on')->form());
        self::assertResponseRedirects('/admin/api-apps#mcp');
        self::assertStringContainsString('http://localhost/mcp', $this->client->followRedirect()->filter('#mcp-switch')->text());
        self::assertTrue(self::getContainer()->get(McpSwitch::class)->enabled());
    }

    public function testNoBearerNoServer(): void
    {
        $this->enable();
        $this->client->request('POST', '/mcp', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertResponseStatusCodeSame(401);
        self::assertSame('Bearer', $this->client->getResponse()->headers->get('WWW-Authenticate'));

        // With applications on, the challenge leads a client such as claude.ai to OAuth.
        self::getContainer()->get(OAuthApps::class)->enable(true);
        $this->client->request('POST', '/mcp', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertResponseStatusCodeSame(401);
        self::assertStringContainsString('resource_metadata="http://localhost/.well-known/oauth-protected-resource/mcp"', (string) $this->client->getResponse()->headers->get('WWW-Authenticate'));
        $this->client->request('GET', '/.well-known/oauth-protected-resource/mcp');
        self::assertResponseIsSuccessful();
        self::assertSame('http://localhost/mcp', self::decoded($this->client)['resource']);
    }

    public function testTheTransport(): void
    {
        $this->enable();
        $this->client->request('GET', '/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);
        self::assertResponseStatusCodeSame(405);
        self::assertResponseHeaderSame('Allow', 'POST');

        // A notification: nothing to answer.
        $this->post(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
        self::assertResponseStatusCodeSame(202);
        self::assertSame('', (string) $this->client->getResponse()->getContent());

        $this->client->request('POST', '/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token, 'CONTENT_TYPE' => 'application/json'], content: 'not json');
        self::assertResponseStatusCodeSame(400);
        self::assertSame(-32700, self::error($this->client)['code']);

        $this->post([['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame(-32600, self::error($this->client)['code']);

        // A page of another site may not call it (DNS rebinding).
        $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['HTTP_ORIGIN' => 'https://evil.example']);
        self::assertResponseStatusCodeSame(403);

        // Every answer counts against the key's rate limit.
        $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']);
        self::assertResponseIsSuccessful();
        self::assertResponseHasHeader('RateLimit-Limit');
        self::assertResponseHasHeader('RateLimit-Remaining');
    }

    public function testTheHandshakeOfTheRevisionsBefore(): void
    {
        $this->enable();
        $result = $this->rpc('initialize', self::initialize('2025-06-18'));
        self::assertSame('2025-06-18', $result['protocolVersion']);
        self::assertSame(['tools', 'resources', 'prompts'], array_keys(self::map($result['capabilities'])));
        self::assertSame('metadata-driven', self::map($result['serverInfo'])['name']);
        self::assertSame(self::getContainer()->getParameter('app.version'), self::map($result['serverInfo'])['version']);
        self::assertIsString($result['instructions']);
        self::assertStringContainsString('list_objects', $result['instructions']);
        self::assertArrayNotHasKey('resultType', $result);

        // A revision not spoken here: the newest with initialize.
        self::assertSame('2025-11-25', $this->rpc('initialize', self::initialize('2024-11-05'))['protocolVersion']);

        self::assertSame([], $this->rpc('ping', [], ['HTTP_MCP_PROTOCOL_VERSION' => '2025-06-18']));
        $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['HTTP_MCP_PROTOCOL_VERSION' => '1999-01-01']);
        self::assertResponseStatusCodeSame(400);

        $error = $this->rpcError('server/discover', []);
        self::assertSame(-32601, $error['code']);
    }

    public function testTheToolsAsTheRevisionsBeforeListThem(): void
    {
        $this->enable();
        $tools = self::list($this->rpc('tools/list', [])['tools']);
        $byName = array_column($tools, null, 'name');
        self::assertSame(['add_field', 'aggregate_records', 'archive_field', 'archive_object', 'change_navigation', 'create_object', 'create_record', 'delete_block', 'delete_dashboard', 'delete_draft', 'delete_form', 'delete_record', 'delete_view', 'describe_object', 'describe_platform', 'export_draft', 'get_block', 'get_dashboard', 'get_draft', 'get_form', 'get_navigation', 'get_record', 'install_draft', 'list_blocks', 'list_conversations', 'list_dashboards', 'list_drafts', 'list_message_recipients', 'list_objects', 'list_roles', 'list_views', 'list_workflows', 'preview_block', 'preview_dashboard', 'preview_draft', 'preview_upgrade', 'read_conversation', 'read_dashboard', 'record_history', 'run_workflow', 'save_block', 'save_dashboard', 'save_form', 'save_role', 'save_view', 'search_records', 'send_message', 'transition_record', 'update_field', 'update_object', 'update_record', 'upgrade_draft', 'validate_draft', 'write_draft'], array_keys($byName));
        foreach (['get_block', 'list_blocks', 'preview_block', 'get_dashboard', 'list_dashboards', 'preview_dashboard', 'read_dashboard', 'aggregate_records', 'describe_object', 'describe_platform', 'get_draft', 'get_form', 'get_navigation', 'get_record', 'list_drafts', 'list_objects', 'list_roles', 'list_views', 'list_workflows', 'preview_draft', 'preview_upgrade', 'record_history', 'search_records', 'validate_draft', 'list_conversations', 'list_message_recipients', 'read_conversation'] as $name) {
            $annotations = self::map($byName[$name]['annotations']);
            self::assertTrue($annotations['readOnlyHint']);
            self::assertFalse($annotations['destructiveHint']);
        }
        foreach ($byName as $tool) {
            self::assertSame('object', self::map($tool['inputSchema'])['type']);
        }
        self::assertArrayNotHasKey('ttlMs', $this->rpc('tools/list', []));
    }

    public function testTheRevisionWithoutHandshake(): void
    {
        $this->enable();
        $discovered = $this->modern('server/discover');
        self::assertSame('complete', $discovered['resultType']);
        self::assertSame(['2026-07-28', '2025-11-25', '2025-06-18', '2025-03-26'], $discovered['supportedVersions']);
        self::assertIsInt($discovered['ttlMs']);
        self::assertSame('private', $discovered['cacheScope']);
        self::assertSame('metadata-driven', self::map(self::map($discovered['_meta'])['io.modelcontextprotocol/serverInfo'])['name']);

        $tools = $this->modern('tools/list');
        self::assertSame('complete', $tools['resultType']);
        self::assertSame('public', $tools['cacheScope']);

        $call = $this->modern('tools/call', ['name' => 'list_objects', 'arguments' => []]);
        self::assertSame('complete', $call['resultType']);
        self::assertFalse($call['isError']);

        // The headers say what the body says.
        $codes = [];
        $this->modern('tools/call', ['name' => 'list_objects', 'arguments' => []], ['HTTP_MCP_NAME' => 'get_record'], 400);
        $codes[] = self::error($this->client)['code'];
        $this->modern('tools/list', [], ['HTTP_MCP_METHOD' => 'tools/call'], 400);
        $codes[] = self::error($this->client)['code'];
        $this->modern('tools/list', [], ['HTTP_MCP_PROTOCOL_VERSION' => '2025-11-25'], 400);
        $codes[] = self::error($this->client)['code'];
        self::assertSame([-32020, -32020, -32020], $codes);

        // A revision not spoken here.
        $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2030-01-01', 'io.modelcontextprotocol/clientCapabilities' => []]]], ['HTTP_MCP_PROTOCOL_VERSION' => '2030-01-01', 'HTTP_MCP_METHOD' => 'tools/list']);
        self::assertResponseStatusCodeSame(400);
        $error = self::error($this->client);
        self::assertSame(-32022, $error['code']);
        self::assertSame('2030-01-01', self::map($error['data'])['requested']);

        $this->modern('nothing/here', [], [], 404);
        self::assertSame(-32601, self::error($this->client)['code']);

        // Not found: -32602 and its address.
        $this->modern('resources/read', ['uri' => 'metadata-driven://nothing'], [], 200);
        $error = self::error($this->client);
        self::assertSame(-32602, $error['code']);
        self::assertSame(['uri' => 'metadata-driven://nothing'], $error['data']);
    }

    public function testTheModelAsTheKeyMayReadIt(): void
    {
        $this->enable();
        $objects = self::list($this->tool('list_objects')['objects']);
        self::assertSame(['employee'], array_column($objects, 'name'));

        $employee = $this->tool('describe_object', ['object' => 'employee']);
        $fields = array_column(self::list($employee['fields']), null, 'name');
        self::assertArrayHasKey('name', $fields);
        self::assertArrayNotHasKey('salary', $fields);
        self::assertSame('select', self::map($fields['level'])['type']);
        self::assertFalse(self::map($fields['name'])['writable']);

        self::assertStringContainsString('list_objects', $this->toolError('describe_object', ['object' => 'department']));
        $this->toolError('describe_object', ['object' => 'nothing']);
    }

    public function testSearchAndRead(): void
    {
        $this->enable();
        $ada = $this->employee('Ada', 'senior', 100);
        $this->employee('Grace', 'senior', 200);
        $this->employee('Linus', 'junior', 300);

        $page = $this->tool('search_records', ['object' => 'employee', 'filters' => [['field' => 'level', 'operator' => 'eq', 'value' => 'senior']], 'sort' => 'name', 'limit' => 1]);
        self::assertSame(2, $page['total']);
        $records = self::list($page['records']);
        self::assertSame('Ada', self::map($records[0]['values'])['name']);
        self::assertArrayNotHasKey('salary', self::map($records[0]['values']));
        self::assertIsString($page['next']);
        $next = $this->tool('search_records', ['object' => 'employee', 'filters' => [['field' => 'level', 'operator' => 'eq', 'value' => 'senior']], 'sort' => 'name', 'limit' => 1, 'cursor' => $page['next']]);
        self::assertSame('Grace', self::map(self::list($next['records'])[0]['values'])['name']);
        self::assertNull($next['next']);

        self::assertSame(1, $this->tool('search_records', ['object' => 'employee', 'query' => 'Linus'])['total']);
        self::assertSame(2, $this->tool('search_records', ['object' => 'employee', 'filters' => [['field' => 'level', 'operator' => 'in', 'value' => ['senior']]]])['total']);
        // The salary is not the key's to filter on.
        $this->toolError('search_records', ['object' => 'employee', 'filters' => [['field' => 'salary', 'operator' => 'gt', 'value' => 150]]]);

        $record = $this->tool('get_record', ['object' => 'employee', 'id' => $ada->id]);
        self::assertSame($ada->id, $record['id']);
        self::assertArrayNotHasKey('salary', self::map($record['values']));
        $this->toolError('get_record', ['object' => 'employee', 'id' => '00000000-0000-0000-0000-000000000000']);

        $history = $this->tool('record_history', ['object' => 'employee', 'id' => $ada->id]);
        self::assertNotEmpty(self::list($history['entries']));
        self::assertNull($history['next']);
    }

    /**
     * The names of the records a record points at, beside their ids, for whoever may read them.
     */
    public function testTheNamesOfRelatedRecords(): void
    {
        $this->enable();
        $container = self::getContainer();
        $metadata = $container->get(MetadataManagerInterface::class);
        $records = $container->get(RecordManagerInterface::class);
        $roles = $container->get(WorkspaceRolesInterface::class);
        $metadata->createField('employee', 'department', 'relation', 'Department', settings: ['target' => 'department']);
        $metadata->createField('employee', 'visits', 'many_to_many', 'Visits', settings: ['target' => 'department']);
        $sales = $records->create(new RecordInput('department', ['name' => 'Sales']))->id;
        $legal = $records->create(new RecordInput('department', ['name' => 'Legal']))->id;
        $ada = $records->create(new RecordInput('employee', ['name' => 'Ada', 'department' => $sales, 'visits' => [$sales, $legal]]))->id;
        $records->create(new RecordInput('employee', ['name' => 'Grace']));

        // Departments are not the key's to read: their ids only, as before.
        $record = $this->tool('get_record', ['object' => 'employee', 'id' => $ada]);
        self::assertSame($sales, self::map($record['values'])['department']);
        self::assertArrayNotHasKey('names', $record);

        $container->get(PermissionSynchronizer::class)->syncAll();
        $roles->setPermissions('ROLE_READER', [Permissions::record('employee', RecordAction::Read), Permissions::record('department', RecordAction::Read)]);
        $record = $this->tool('get_record', ['object' => 'employee', 'id' => $ada]);
        self::assertSame($sales, self::map($record['values'])['department']);
        $names = self::map($record['names']);
        self::assertSame([$sales => 'Sales'], $names['department']);
        self::assertEqualsCanonicalizing([$sales => 'Sales', $legal => 'Legal'], $names['visits']);

        $page = self::list($this->tool('search_records', ['object' => 'employee', 'sort' => 'name'])['records']);
        self::assertSame([$sales => 'Sales'], self::map($page[0]['names'])['department']);
        self::assertArrayNotHasKey('names', $page[1]);

        $contents = self::list($this->rpc('resources/read', ['uri' => 'metadata-driven://objects/employee/records/'.$ada])['contents']);
        self::assertStringContainsString('"names":{"department":{"'.$sales.'":"Sales"}', (string) self::scalar($contents[0]['text']));

        // Of the departments in their read scope only.
        $policies = $container->get(RecordPoliciesInterface::class);
        $onlyLegal = RuleJson::decodeString('{"field":"name","op":"eq","value":"Legal"}');
        $policies->save(new RecordPolicy('ROLE_READER', 'department', RecordAction::Read, $onlyLegal));
        self::assertSame(['visits' => [$legal => 'Legal']], $this->tool('get_record', ['object' => 'employee', 'id' => $ada])['names']);

        // And whose name they may read.
        $metadata->createField('department', 'floor', 'number', 'Floor');
        $policies->save(new RecordPolicy('ROLE_READER', 'department', RecordAction::Read, null, ['floor']));
        self::assertArrayNotHasKey('names', $this->tool('get_record', ['object' => 'employee', 'id' => $ada]));
    }

    /**
     * The rows of a junction object are records too; an integer key's ids are the names' keys; a
     * record without a name has none.
     */
    public function testTheNamesInJunctionRows(): void
    {
        $this->enable();
        $container = self::getContainer();
        $metadata = $container->get(MetadataManagerInterface::class);
        $records = $container->get(RecordManagerInterface::class);
        $metadata->createObject('skill', 'Skill', 'Skills', keyType: KeyType::Integer);
        $metadata->createField('skill', 'title', 'text', 'Title');
        $metadata->createObject('person_skill', 'Person skill', 'Person skills');
        $metadata->createField('person_skill', 'employee', 'relation', 'Employee', required: true, settings: ['target' => 'employee', 'onDelete' => 'cascade']);
        $metadata->createField('person_skill', 'skill', 'relation', 'Skill', required: true, settings: ['target' => 'skill', 'onDelete' => 'cascade']);
        $metadata->addUniqueTogether('person_skill', ['employee', 'skill']);
        $metadata->createField('employee', 'mastered', 'many_to_many', 'Mastered', settings: ['target' => 'skill', 'through' => 'person_skill', 'throughSource' => 'employee', 'throughTarget' => 'skill']);
        $ada = $records->create(new RecordInput('employee', ['name' => 'Ada']))->id;
        $poetry = $records->create(new RecordInput('skill', ['title' => 'Poetry']))->id;
        $unnamed = $records->create(new RecordInput('skill', []))->id;
        foreach ([$poetry, $unnamed] as $skill) {
            $records->create(new RecordInput('person_skill', ['employee' => $ada, 'skill' => $skill]));
        }
        $container->get(PermissionSynchronizer::class)->syncAll();
        $container->get(WorkspaceRolesInterface::class)->setPermissions('ROLE_READER', array_map(static fn (string $object): string => Permissions::record($object, RecordAction::Read), ['employee', 'skill', 'person_skill']));

        $record = $this->tool('get_record', ['object' => 'employee', 'id' => $ada]);
        self::assertSame(['mastered' => [(int) $poetry => 'Poetry']], $record['names']);
        $rows = array_column(self::list(self::map($record['rows'])['mastered']), 'names');
        self::assertEqualsCanonicalizing([
            ['employee' => [$ada => 'Ada'], 'skill' => [(int) $poetry => 'Poetry']],
            ['employee' => [$ada => 'Ada']],
        ], $rows);
    }

    public function testCountsAndSums(): void
    {
        $this->enable();
        $container = self::getContainer();
        $metadata = $container->get(MetadataManagerInterface::class);
        $records = $container->get(RecordManagerInterface::class);
        $metadata->createField('employee', 'cost', 'number', 'Cost', settings: ['decimals' => 2]);
        $metadata->createField('employee', 'hired', 'date', 'Hired');
        $metadata->createField('employee', 'department', 'relation', 'Department', settings: ['target' => 'department']);
        $sales = $records->create(new RecordInput('department', ['name' => 'Sales']))->id;
        foreach ([['Ada', 'senior', '10.50', '2026-01-05', $sales], ['Grace', 'senior', '20.00', '2026-02-05', $sales], ['Linus', 'junior', '5.00', '2026-02-07', null]] as [$name, $level, $cost, $hired, $department]) {
            $records->create(new RecordInput('employee', ['name' => $name, 'level' => $level, 'salary' => 100, 'cost' => $cost, 'hired' => $hired, 'department' => $department]));
        }

        self::assertSame(['total' => ['count' => 3]], $this->tool('aggregate_records', ['object' => 'employee']));
        self::assertSame([
            'total' => ['count' => 3, 'sum' => ['cost' => '35.50'], 'max' => ['hired' => '2026-02-07']],
            'groups' => [
                ['group' => 'senior', 'label' => 'Senior', 'count' => 2, 'sum' => ['cost' => '30.50'], 'max' => ['hired' => '2026-02-05']],
                ['group' => 'junior', 'label' => 'Junior', 'count' => 1, 'sum' => ['cost' => '5.00'], 'max' => ['hired' => '2026-02-07']],
            ],
            'more' => false,
        ], $this->tool('aggregate_records', ['object' => 'employee', 'group_by' => 'level', 'sum' => ['cost'], 'max' => ['hired']]));
        // The total is over every group, those not given included.
        self::assertSame(['total' => ['count' => 3, 'sum' => ['cost' => '35.50']], 'groups' => [['group' => 'junior', 'label' => 'Junior', 'count' => 1, 'sum' => ['cost' => '5.00']]], 'more' => true], $this->tool('aggregate_records', ['object' => 'employee', 'group_by' => 'level', 'sum' => ['cost'], 'sort' => 'sum.cost', 'limit' => 1]));
        self::assertSame([['group' => '2026-01', 'count' => 1], ['group' => '2026-02', 'count' => 1]], $this->tool('aggregate_records', ['object' => 'employee', 'group_by' => 'hired', 'filters' => [['field' => 'level', 'operator' => 'eq', 'value' => 'senior']]])['groups']);

        // A department they may not read is its id, then its name.
        self::assertSame([['group' => $sales, 'count' => 2], ['group' => null, 'count' => 1]], $this->tool('aggregate_records', ['object' => 'employee', 'group_by' => 'department'])['groups']);
        $container->get(PermissionSynchronizer::class)->syncAll();
        $container->get(WorkspaceRolesInterface::class)->setPermissions('ROLE_READER', [Permissions::record('employee', RecordAction::Read), Permissions::record('department', RecordAction::Read)]);
        self::assertSame([['group' => $sales, 'label' => 'Sales', 'count' => 2], ['group' => null, 'count' => 1]], $this->tool('aggregate_records', ['object' => 'employee', 'group_by' => 'department'])['groups']);

        // The salary is not the key's to read, by any way.
        foreach ([['sum' => ['salary']], ['min' => ['salary']], ['group_by' => 'salary'], ['filters' => [['field' => 'salary', 'operator' => 'gt', 'value' => 1]]]] as $arguments) {
            self::assertStringContainsString('"salary" of "employee" cannot be read', $this->toolError('aggregate_records', ['object' => 'employee'] + $arguments));
        }
        self::assertStringContainsString('sort: one of group, count, sum.cost', $this->toolError('aggregate_records', ['object' => 'employee', 'group_by' => 'level', 'sum' => ['cost'], 'sort' => 'cost']));
        self::assertStringContainsString('period: only with group_by', $this->toolError('aggregate_records', ['object' => 'employee', 'period' => 'month']));
        self::assertStringContainsString('has no field "nothing"', $this->toolError('aggregate_records', ['object' => 'employee', 'group_by' => 'nothing']));
    }

    public function testTheArgumentsAreChecked(): void
    {
        $this->enable();
        self::assertStringContainsString('arguments.object: required.', $this->toolError('describe_object', []));
        self::assertStringContainsString('not an argument of this tool', $this->toolError('list_objects', ['other' => 1]));
        self::assertStringContainsString('arguments.limit', $this->toolError('search_records', ['object' => 'employee', 'limit' => 500]));
        self::assertStringContainsString('arguments.filters[0].operator', $this->toolError('search_records', ['object' => 'employee', 'filters' => [['field' => 'name', 'operator' => 'like', 'value' => 'x']]]));

        $error = $this->rpcError('tools/call', ['name' => 'drop_everything', 'arguments' => []]);
        self::assertSame(-32602, $error['code']);
        self::assertSame('Unknown tool: drop_everything', $error['message']);
    }

    public function testTheObjectsAsResources(): void
    {
        $this->enable();
        $ada = $this->employee('Ada', 'senior', 100);
        $resources = self::list($this->rpc('resources/list', [])['resources']);
        $uris = array_column($resources, 'uri');
        sort($uris);
        self::assertSame(['metadata-driven://objects/employee', 'metadata-driven://platform'], $uris);
        $templates = self::list($this->rpc('resources/templates/list', [])['resourceTemplates']);
        self::assertSame(['metadata-driven://objects/{object}', 'metadata-driven://objects/{object}/records/{id}'], array_column($templates, 'uriTemplate'));

        $contents = self::list($this->rpc('resources/read', ['uri' => 'metadata-driven://objects/employee'])['contents']);
        self::assertSame('application/json', $contents[0]['mimeType']);
        $described = json_decode((string) self::scalar($contents[0]['text']), true);
        self::assertIsArray($described);
        self::assertSame('employee', $described['name']);

        $contents = self::list($this->rpc('resources/read', ['uri' => 'metadata-driven://objects/employee/records/'.$ada->id])['contents']);
        self::assertStringContainsString('"Ada"', (string) self::scalar($contents[0]['text']));
        self::assertStringNotContainsString('salary', (string) self::scalar($contents[0]['text']));

        $error = $this->rpcError('resources/read', ['uri' => 'metadata-driven://objects/department']);
        self::assertSame(-32602, $error['code']);
        self::assertSame(['uri' => 'metadata-driven://objects/department'], $error['data']);
    }

    public function testAPersonalToken(): void
    {
        $this->enable();
        self::createUser(self::MEMBER);
        foreach (['ROLE_READER', Permissions::API_TOKENS] as $item) {
            self::getContainer()->get(RbacManagerInterface::class)->assign(self::MEMBER, $item);
        }
        $this->token = self::getContainer()->get(ApiKeyManager::class)->createPersonal('Assistant', self::MEMBER, ApiKeyScope::Read, 30)->token;
        self::assertSame(['employee'], array_column(self::list($this->tool('list_objects')['objects']), 'name'));
    }

    public function testAnApplicationTheMemberAllowed(): void
    {
        $this->enable();
        self::getContainer()->get(OAuthApps::class)->enable(true);
        self::signIn($this->client, self::MEMBER, ['ROLE_READER', Permissions::API_TOKENS]);
        $this->client->request('POST', '/oauth/register', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'client_name' => 'Test assistant',
            'redirect_uris' => [self::REDIRECT],
            'token_endpoint_auth_method' => 'none',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $clientId = self::scalar(self::decoded($this->client)['client_id']);

        $verifier = str_repeat('verifier', 8);
        $crawler = $this->client->request('GET', '/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'scope' => 'records:read',
            'state' => 'state-1',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'resource' => 'http://localhost/mcp',
        ]));
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Allow')->form());
        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $query);
        $this->client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $query['code'] ?? '', 'redirect_uri' => self::REDIRECT, 'client_id' => $clientId, 'code_verifier' => $verifier]);
        self::assertResponseIsSuccessful();
        $this->token = (string) self::scalar(self::decoded($this->client)['access_token']);

        self::assertSame(['employee'], array_column(self::list($this->tool('list_objects')['objects']), 'name'));
    }

    private function enable(): void
    {
        self::getContainer()->get(McpSwitch::class)->enable(true);
    }

    private function employee(string $name, string $level, int $salary): RecordOutput
    {
        return self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('employee', ['name' => $name, 'level' => $level, 'salary' => $salary]));
    }

    /**
     * @return array<string, mixed>
     */
    private static function initialize(string $version = '2025-11-25'): array
    {
        return ['protocolVersion' => $version, 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']];
    }

    /**
     * @param array<mixed>          $message
     * @param array<string, string> $server
     */
    private function post(array $message, array $server = []): void
    {
        $this->client->request('POST', '/mcp', server: $server + [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
        ], content: json_encode($message, \JSON_THROW_ON_ERROR));
    }

    /**
     * A request of the revisions with initialize: its result.
     *
     * @param array<string, mixed>  $params
     * @param array<string, string> $server
     *
     * @return array<string, mixed>
     */
    private function rpc(string $method, array $params, array $server = []): array
    {
        $this->post(['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => (object) $params], $server);
        if (404 === $this->client->getResponse()->getStatusCode()) {
            return [];
        }
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        $answer = self::decoded($this->client);
        self::assertSame(7, $answer['id']);
        self::assertArrayHasKey('result', $answer, (string) $this->client->getResponse()->getContent());

        return self::map($answer['result']);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function rpcError(string $method, array $params): array
    {
        $this->post(['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => (object) $params]);

        return self::error($this->client);
    }

    /**
     * A request of 2026-07-28: its _meta and headers, as wrong as $headers make them.
     *
     * @param array<string, mixed>  $params
     * @param array<string, string> $headers
     *
     * @return array<string, mixed>
     */
    private function modern(string $method, array $params = [], array $headers = [], int $status = 200): array
    {
        $params['_meta'] = [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => (object) [],
            'io.modelcontextprotocol/clientInfo' => ['name' => 'test', 'version' => '1'],
        ];
        $named = $params['name'] ?? $params['uri'] ?? null;
        $this->post(['jsonrpc' => '2.0', 'id' => 'a', 'method' => $method, 'params' => $params], $headers + array_filter([
            'HTTP_MCP_PROTOCOL_VERSION' => '2026-07-28',
            'HTTP_MCP_METHOD' => $method,
            'HTTP_MCP_NAME' => \is_string($named) ? $named : null,
        ]));
        self::assertResponseStatusCodeSame($status, (string) $this->client->getResponse()->getContent());
        $answer = self::decoded($this->client);

        return \array_key_exists('result', $answer) ? self::map($answer['result']) : [];
    }

    /**
     * A tool's structured result.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function tool(string $name, array $arguments = []): array
    {
        $result = $this->rpc('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        self::assertFalse($result['isError'], json_encode($result, \JSON_THROW_ON_ERROR));
        $text = self::list($result['content'])[0]['text'];
        self::assertSame(json_decode((string) self::scalar($text), true), json_decode((string) json_encode($result['structuredContent']), true));

        return self::map($result['structuredContent']);
    }

    /**
     * A tool's refusal: what it says.
     *
     * @param array<string, mixed> $arguments
     */
    private function toolError(string $name, array $arguments): string
    {
        $result = $this->rpc('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        self::assertTrue($result['isError']);

        return (string) self::scalar(self::list($result['content'])[0]['text']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function error(KernelBrowser $client): array
    {
        $answer = self::decoded($client);
        self::assertArrayHasKey('error', $answer, (string) $client->getResponse()->getContent());

        return self::map($answer['error']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function decoded(KernelBrowser $client): array
    {
        return self::map(json_decode((string) $client->getResponse()->getContent(), true));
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
