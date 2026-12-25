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
use App\Module\Dashboard\Application\DashboardAdministration;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Repository\DashboardShareRepository;
use App\Module\Dashboard\Domain\Repository\PersonalDashboardRepository;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Tests\Support\SignsIn;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The dashboards through the MCP server (docs/mcp.md): what one shows, with the rights of the
 * caller; its definition proposed, tried, saved and deleted, for whoever administers the model.
 */
final class McpDashboardToolsTest extends WebTestCase
{
    use SignsIn;

    private const string SALES = <<<'YAML'
        label: Sales
        roles: [ROLE_SELLER]
        filters:
          - { name: closed, type: period, label: Closed, fields: { deal: closed_on } }
          - { name: stage, type: choice, label: Stage, fields: { deal: stage }, default: won }
          - { name: customer, type: record, label: Customer, object: customer, fields: { deal: customer } }
        tiles:
          - { type: number, label: Total, object: deal, value: sum.amount }
          - { type: table, label: By customer, object: deal, group_by: customer, values: [count, sum.amount], sort: group }
          - { type: records, label: Largest, object: deal, fields: [name, amount], sort: -amount }
          - { type: number, label: Customers, object: customer }
          - { type: number, label: Cost, object: deal, value: sum.cost }
        YAML;

    private KernelBrowser $client;

    private string $token;

    /** @var array<string, string> */
    private array $tokens = [];

    private string $acme;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $container = self::getContainer();
        $limits = $container->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $limits);
        $limits->clear();
        $metadata = $container->get(MetadataManagerInterface::class);
        $metadata->createObject('customer', 'Customer', 'Customers');
        $metadata->createField('customer', 'name', 'text', 'Name');
        $metadata->createObject('deal', 'Deal', 'Deals');
        $metadata->createField('deal', 'name', 'text', 'Name');
        $metadata->createField('deal', 'stage', 'select', 'Stage', settings: ['options' => [['value' => 'open', 'label' => 'Open'], ['value' => 'won', 'label' => 'Won']]]);
        $metadata->createField('deal', 'amount', 'number', 'Amount');
        $metadata->createField('deal', 'cost', 'number', 'Cost');
        $metadata->createField('deal', 'closed_on', 'date', 'Closed on');
        $metadata->createField('deal', 'customer', 'relation', 'Customer', settings: ['target' => 'customer']);
        $metadata->restrictField('deal', 'cost', FieldRestriction::Read);
        $records = $container->get(RecordManagerInterface::class);
        $this->acme = $records->create(new RecordInput('customer', ['name' => 'Acme']))->id;
        foreach ([['Chairs', 'won', 100, '2026-01-10', $this->acme], ['Tables', 'won', 50, '2026-02-10', null], ['Lamps', 'open', 7, '2026-02-11', $this->acme]] as [$name, $stage, $amount, $closed, $customer]) {
            $records->create(new RecordInput('deal', ['name' => $name, 'stage' => $stage, 'amount' => $amount, 'cost' => 1, 'closed_on' => $closed, 'customer' => $customer]));
        }
        $container->get(PermissionSynchronizer::class)->syncAll();
        $roles = $container->get(WorkspaceRolesInterface::class);
        $read = [Permissions::record('deal', RecordAction::Read), Permissions::record('customer', RecordAction::Read)];
        $roles->createRole('ROLE_SELLER', null, $read);
        $roles->createRole('ROLE_CLERK', null, [Permissions::record('deal', RecordAction::Read)]);
        $roles->createRole('ROLE_BUILDER', null, [Permissions::ADMINISTER, ...$read]);
        foreach (['ROLE_SELLER', 'ROLE_CLERK', 'ROLE_BUILDER'] as $role) {
            $this->tokens[$role] = $container->get(ApiKeyManager::class)->create($role, $role, null, null)->token;
        }
        $this->token = $this->tokens['ROLE_BUILDER'];
        $container->get(McpSwitch::class)->enable(true);
    }

    public function testReadsADashboardWithTheRightsOfTheCaller(): void
    {
        $this->dashboards()->create('sales', self::SALES);
        $this->token = $this->tokens['ROLE_SELLER'];

        self::assertSame([['name' => 'sales', 'title' => 'Sales', 'description' => null, 'section' => null, 'tiles' => ['Total', 'By customer', 'Largest', 'Customers', 'Cost']]], $this->tool('list_dashboards')['dashboards']);
        $sales = $this->tool('read_dashboard', ['dashboard' => 'sales']);
        self::assertSame([['closed', null], ['stage', 'won'], ['customer', null]], array_map(static fn (array $filter): array => [$filter['name'], $filter['value']], self::list($sales['filters'])));
        [$total, $table, $largest, $customers, $cost] = self::list($sales['tiles']);
        self::assertSame(['150', 2], [$total['value'], $total['records']]);
        self::assertSame(['Customer', 'Records', 'Sum of Amount'], $table['columns']);
        self::assertContains(['Acme', '1', '100'], (array) $table['rows']);
        self::assertSame(['2', '150'], $table['total']);
        self::assertSame([['Chairs', '100'], ['Tables', '50']], array_column(self::list($largest['rows']), 'cells'));
        self::assertSame(['1', ['stage']], [$customers['value'], $customers['notFilteredBy']]);
        // A field they may not read, and no word of why.
        self::assertSame(['tile' => 5, 'type' => 'number', 'title' => 'Cost', 'object' => 'deal', 'available' => false], $cost);

        // Not theirs to open: as if it were not there.
        $this->token = $this->tokens['ROLE_CLERK'];
        self::assertSame([], $this->tool('list_dashboards')['dashboards']);
        self::assertStringContainsString('No dashboard "sales" for you', $this->toolError('read_dashboard', ['dashboard' => 'sales']));
    }

    public function testAMembersOwnDashboardIsReadThroughTheirTokenOnly(): void
    {
        $container = self::getContainer();
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_MAKER', null, [Permissions::record('deal', RecordAction::Read), Permissions::PERSONAL_DASHBOARDS, Permissions::API_TOKENS]);
        foreach (['ada', 'bob'] as $name) {
            self::createUser($name.'@example.com');
            $container->get(RbacManagerInterface::class)->assign($name.'@example.com', 'ROLE_MAKER');
            $this->tokens[$name] = $container->get(ApiKeyManager::class)->createPersonal('Assistant', $name.'@example.com', ApiKeyScope::Read, 30)->token;
        }
        $id = Uuid::v7()->toRfc4122();
        $now = new \DateTimeImmutable();
        $container->get(PersonalDashboardRepository::class)->add('ada@example.com', Dashboard::personal($id, "label: Mine\ntiles: [{ type: number, label: Deals, object: deal }]", $now, $now));

        $this->token = $this->tokens['ada'];
        self::assertSame([['name' => $id, 'title' => 'Mine', 'description' => null, 'section' => null, 'personal' => true, 'tiles' => ['Deals']]], $this->tool('list_dashboards')['dashboards']);
        self::assertSame('3', self::list($this->tool('read_dashboard', ['dashboard' => $id])['tiles'])[0]['value']);
        foreach (['bob', 'ROLE_BUILDER'] as $other) {
            $this->token = $this->tokens[$other];
            self::assertSame([], $this->tool('list_dashboards')['dashboards']);
            self::assertStringContainsString('No dashboard "'.$id.'" for you', $this->toolError('read_dashboard', ['dashboard' => $id]));
        }

        $container->get(DashboardShareRepository::class)->shareWithRole($id, 'ROLE_MAKER');
        $this->token = $this->tokens['bob'];
        self::assertSame([['name' => $id, 'title' => 'Mine', 'description' => null, 'section' => null, 'shared_by' => 'Ada Lovelace', 'tiles' => ['Deals']]], $this->tool('list_dashboards')['dashboards']);
        self::assertSame('3', self::list($this->tool('read_dashboard', ['dashboard' => $id])['tiles'])[0]['value']);
    }

    public function testTheFiltersAreChosenOrRefused(): void
    {
        $this->dashboards()->create('sales', self::SALES);
        $this->token = $this->tokens['ROLE_SELLER'];
        $total = fn (array $filters): mixed => self::list($this->tool('read_dashboard', ['dashboard' => 'sales', 'tile' => 1, 'filters' => $filters])['tiles'])[0]['value'];

        self::assertSame('157', $total(['stage' => '']));
        self::assertSame('57', $total(['stage' => '', 'closed' => '2026-02-01..2026-02-28']));
        self::assertSame('100', $total(['closed' => '..2026-01-31']));
        self::assertSame('100', $total(['customer' => $this->acme]));

        foreach ([['stage' => 'lost'], ['closed' => 'someday'], ['closed' => 'custom'], ['closed' => '..'], ['closed' => '2026-02-31..'], ['customer' => 'acme'], ['stage' => ['won']], ['owner' => 'me']] as $filters) {
            $this->toolError('read_dashboard', ['dashboard' => 'sales', 'filters' => $filters]);
        }
        self::assertStringContainsString('open, won', $this->toolError('read_dashboard', ['dashboard' => 'sales', 'filters' => ['stage' => 'lost']]));
        self::assertStringContainsString('no tile 9: it has 5', $this->toolError('read_dashboard', ['dashboard' => 'sales', 'tile' => 9]));
    }

    public function testProposesTriesSavesAndDeletesADashboard(): void
    {
        $proposed = $this->tool('get_dashboard', ['from' => 'object:deal']);
        self::assertSame(['deal', false], [$proposed['name'], $proposed['saved']]);
        $definition = (string) self::scalar($proposed['definition']);
        self::assertStringNotContainsString('cost', $definition);
        $preview = $this->tool('preview_dashboard', ['definition' => $definition]);
        self::assertSame('3', self::list($preview['tiles'])[0]['value']);
        self::assertSame([], $this->dashboards()->all(), 'Nothing is saved.');

        self::assertSame(['name' => 'deal', 'made' => true, 'address' => '/d/deal'], $this->tool('save_dashboard', ['dashboard' => 'deal', 'definition' => $definition]));
        self::assertSame(['name' => 'deal', 'saved' => true, 'definition' => $definition], $this->tool('get_dashboard', ['dashboard' => 'deal']));
        self::assertSame('deal_2', $this->tool('get_dashboard', ['from' => 'object:deal'])['name']);
        self::assertFalse($this->tool('save_dashboard', ['dashboard' => 'deal', 'definition' => "label: Deals\ntiles:\n  - { type: number, label: All, object: deal }\n"])['made']);
        self::assertSame('Deals', $this->tool('read_dashboard', ['dashboard' => 'deal'])['title']);

        $wrong = "label: Deals\ntiles:\n  - { type: number, label: All, object: nothing }\n  - { type: number, label: Sum, object: deal, value: sum.none }\n";
        foreach (['preview_dashboard' => [], 'save_dashboard' => ['dashboard' => 'deal']] as $tool => $more) {
            $error = $this->toolError($tool, $more + ['definition' => $wrong]);
            self::assertStringContainsString('tiles.1', $error);
            self::assertStringContainsString('tiles.2', $error);
        }
        self::assertSame('Deals', $this->tool('read_dashboard', ['dashboard' => 'deal'])['title'], 'As it was.');
        self::assertStringContainsString('lowercase', $this->toolError('save_dashboard', ['dashboard' => 'My deals', 'definition' => $definition]));
        self::assertStringContainsString('one of the two', $this->toolError('get_dashboard', []));
        self::assertStringContainsString('Nothing "object:none"', $this->toolError('get_dashboard', ['from' => 'object:none']));

        self::assertSame(['deleted' => 'deal'], $this->tool('delete_dashboard', ['dashboard' => 'deal']));
        self::assertStringContainsString('No dashboard "deal"', $this->toolError('delete_dashboard', ['dashboard' => 'deal']));
        self::assertStringContainsString('No dashboard "deal"', $this->toolError('get_dashboard', ['dashboard' => 'deal']));
    }

    public function testTheDefinitionsAreForAdministratorsAndTheirChangesForWhoMayMakeThem(): void
    {
        $this->dashboards()->create('sales', self::SALES);
        $calls = ['get_dashboard' => ['dashboard' => 'sales'], 'preview_dashboard' => ['definition' => self::SALES], 'save_dashboard' => ['dashboard' => 'sales', 'definition' => self::SALES], 'delete_dashboard' => ['dashboard' => 'sales']];
        $this->token = $this->tokens['ROLE_SELLER'];
        foreach ($calls as $tool => $arguments) {
            self::assertStringContainsString('admin.metadata', $this->toolError($tool, $arguments));
        }

        // An administrator's token that only reads.
        self::createUser('ada@example.com');
        foreach (['ROLE_BUILDER', Permissions::API_TOKENS] as $item) {
            self::getContainer()->get(RbacManagerInterface::class)->assign('ada@example.com', $item);
        }
        $this->token = self::getContainer()->get(ApiKeyManager::class)->createPersonal('Reader', 'ada@example.com', ApiKeyScope::Read, 30)->token;
        self::assertSame('sales', $this->tool('get_dashboard', ['dashboard' => 'sales'])['name']);
        // What they may not read themselves they can't put in one, as on the admin page.
        self::assertStringContainsString('"cost" of "deal" cannot be read', $this->toolError('preview_dashboard', ['definition' => self::SALES]));
        self::assertCount(4, self::list($this->tool('preview_dashboard', ['definition' => substr(self::SALES, 0, (int) strrpos(self::SALES, "\n"))])['tiles']));
        foreach (['save_dashboard', 'delete_dashboard'] as $tool) {
            self::assertStringContainsString('may not change the model', $this->toolError($tool, $calls[$tool]));
        }
        self::assertNotNull($this->dashboards()->find('sales'));
    }

    private function dashboards(): DashboardAdministration
    {
        return self::getContainer()->get(DashboardAdministration::class);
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
    private function tool(string $name, array $arguments = []): array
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
