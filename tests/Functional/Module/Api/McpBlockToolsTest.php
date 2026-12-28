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
use App\Module\Block\Application\BlockAdministration;
use App\Module\Block\Application\Layouts;
use App\Module\Block\Domain\Model\Area;
use App\Module\Block\Domain\Model\Region;
use App\Module\Dashboard\Application\DashboardAdministration;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Tests\Support\SignsIn;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The blocks of the pages through the MCP server (docs/mcp.md): listed, tried as a role, saved and
 * deleted, for whoever administers the model.
 */
final class McpBlockToolsTest extends WebTestCase
{
    use SignsIn;

    private const string MENU = "type: menu\nlabel: Sales\nitems:\n  - { object: deal }\n  - { object: cost, label: What we spend }\n  - { page: members }\n  - { url: 'https://example.com/help', label: Help }\n";

    private KernelBrowser $client;

    private string $token;

    /** @var array<string, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $container = self::getContainer();
        $limits = $container->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $limits);
        $limits->clear();
        $metadata = $container->get(MetadataManagerInterface::class);
        foreach (['deal' => 'Deals', 'cost' => 'Costs'] as $object => $plural) {
            $metadata->createObject($object, ucfirst($object), $plural);
            $metadata->createField($object, 'name', 'text', 'Name');
        }
        $container->get(PermissionSynchronizer::class)->syncAll();
        $roles = $container->get(WorkspaceRolesInterface::class);
        $read = Permissions::record('deal', RecordAction::Read);
        $roles->createRole('ROLE_SELLER', null, [$read]);
        $roles->createRole('ROLE_BUILDER', null, [Permissions::ADMINISTER, $read, Permissions::record('cost', RecordAction::Read)]);
        foreach (['ROLE_SELLER', 'ROLE_BUILDER'] as $role) {
            $this->tokens[$role] = $container->get(ApiKeyManager::class)->create($role, $role, null, null)->token;
        }
        $this->token = $this->tokens['ROLE_BUILDER'];
        $container->get(McpSwitch::class)->enable(true);
    }

    public function testMakesABlockAndReplacesItsDefinition(): void
    {
        $saved = $this->tool('save_block', ['block' => 'sales_menu', 'definition' => self::MENU]);
        self::assertSame(['name' => 'sales_menu', 'made' => true, 'places' => [], 'layout' => '/admin/blocks/layout'], $saved);
        self::assertSame(['name' => 'sales_menu', 'definition' => self::MENU, 'places' => []], $this->tool('get_block', ['block' => 'sales_menu']));

        // In a region, by the hand of a person: a change keeps it there.
        $this->layouts()->place(Region::Sidebar, Area::Every, $this->id('sales_menu'));
        $saved = $this->tool('save_block', ['block' => 'sales_menu', 'definition' => str_replace('label: Sales', 'label: Selling', self::MENU)]);
        self::assertSame([false, [['area' => 'every', 'region' => 'sidebar']]], [$saved['made'], $saved['places']]);
        self::assertStringContainsString('label: Selling', (string) $this->blocks()->find('sales_menu')?->source);
    }

    public function testListsTheBlocksWithWhereTheyAre(): void
    {
        $this->blocks()->create('sales_menu', self::MENU);
        $this->blocks()->create('welcome', "type: text\nlabel: Welcome\ntext: '{block:sales_menu}'");
        $this->layouts()->place(Region::Footer, Area::Every, $this->id('welcome'));

        $listed = $this->tool('list_blocks');
        $blocks = array_column(self::list($listed['blocks']), null, 'name');
        self::assertSame(['name' => 'sales_menu', 'label' => 'Sales', 'own' => true, 'type' => 'menu', 'places' => [], 'used_by' => ['block welcome']], $blocks['sales_menu']);
        self::assertSame([['area' => 'every', 'region' => 'footer']], $blocks['welcome']['places']);
        self::assertSame([false, [['area' => 'every', 'region' => 'sidebar']]], [$blocks['records']['own'], $blocks['records']['places']]);
        self::assertContains('members', (array) $listed['pages']);
        self::assertStringContainsString('No block "records" of the workspace', $this->toolError('get_block', ['block' => 'records']));
    }

    public function testPreviewsABlockAsItsReadersMeetIt(): void
    {
        $shown = $this->tool('preview_block', ['definition' => self::MENU]);
        // Its page needs a permission the builder has not.
        self::assertSame(['shown' => true, 'label' => 'Sales', 'type' => 'menu', 'items' => [
            ['label' => 'Deals', 'address' => '/o/deal'],
            ['label' => 'What we spend', 'address' => '/o/cost'],
            ['label' => 'Help', 'address' => 'https://example.com/help'],
        ]], $shown);
        self::assertSame(['Deals', 'Help'], array_column(self::list($this->tool('preview_block', ['definition' => self::MENU, 'role' => 'ROLE_SELLER'])['items']), 'label'));
        self::assertSame(['shown' => false], $this->tool('preview_block', ['definition' => "type: menu\nlabel: Costs\nitems: [{ object: cost }]", 'role' => 'ROLE_SELLER']));
        self::assertStringContainsString('ROLE_BUILDER', $this->toolError('preview_block', ['definition' => self::MENU, 'role' => 'ROLE_NOBODY']));

        $this->blocks()->create('sales_menu', self::MENU);
        self::getContainer()->get(DashboardAdministration::class)->create('sales', "label: Sales\ntiles: [{ type: number, label: Open deals, object: deal }]");
        $this->blocks()->create('open_deals', "type: tile\nlabel: Deals\ndashboard: sales\ntile: Open deals");
        $parts = self::list($this->tool('preview_block', ['definition' => "type: text\nlabel: Hello\ntext: |\n  **Hi** <b>x</b>\n\n  {block:sales_menu}\n\n  {block:open_deals}\n"])['parts']);
        self::assertSame(['html' => '<p><strong>Hi</strong> &lt;b&gt;x&lt;/b&gt;</p>'], $parts[0]);
        self::assertSame(['menu', ['label' => 'Deals', 'type' => 'tile', 'tile' => 'Open deals']], [$parts[1]['type'], $parts[2]]);
        // A block that exists is checked as itself.
        self::assertStringContainsString('places other blocks', $this->toolError('preview_block', ['block' => 'sales_menu', 'definition' => "type: text\nlabel: Me\ntext: '{block:sales_menu}'"]));

        self::assertCount(2, $this->blocks()->all(), 'Nothing is saved.');
    }

    public function testTellsEverythingWrongAtOnce(): void
    {
        $wrong = "type: menu\nlabel: Sales\nvisible_to: [ROLE_GONE]\nitems: [{ object: nothing }, { page: secrets }]";
        foreach (['preview_block' => ['definition' => $wrong], 'save_block' => ['block' => 'sales_menu', 'definition' => $wrong]] as $tool => $arguments) {
            $error = $this->toolError($tool, $arguments);
            foreach (['visible_to: there is no role or permission "ROLE_GONE"', 'items.1.object: there is no "nothing"', 'items.2.page: there is no "secrets"'] as $problem) {
                self::assertStringContainsString($problem, $error);
            }
        }
        self::assertStringContainsString('already a block', $this->toolError('save_block', ['block' => 'records', 'definition' => self::MENU]));
        self::assertSame([], $this->blocks()->all());
    }

    public function testDeletesABlockNothingPlaces(): void
    {
        $this->blocks()->create('sales_menu', self::MENU);
        $this->blocks()->create('welcome', "type: text\nlabel: Welcome\ntext: '{block:sales_menu}'");
        $this->layouts()->place(Region::Sidebar, Area::Every, $menu = $this->id('sales_menu'));

        self::assertStringContainsString('still placed by block welcome', $this->toolError('delete_block', ['block' => 'sales_menu']));
        self::assertSame(['deleted' => 'welcome'], $this->tool('delete_block', ['block' => 'welcome']));
        self::assertSame(['deleted' => 'sales_menu'], $this->tool('delete_block', ['block' => 'sales_menu']));
        self::assertSame([[], []], [$this->blocks()->all(), $this->layouts()->placesOf($menu)]);
        self::assertStringContainsString('No block "sales_menu"', $this->toolError('delete_block', ['block' => 'sales_menu']));
    }

    public function testTheBlocksAreForWhoeverAdministersTheModel(): void
    {
        $this->blocks()->create('sales_menu', self::MENU);
        $calls = ['list_blocks' => [], 'get_block' => ['block' => 'sales_menu'], 'preview_block' => ['definition' => self::MENU], 'save_block' => ['block' => 'mine', 'definition' => self::MENU], 'delete_block' => ['block' => 'sales_menu']];
        $this->token = $this->tokens['ROLE_SELLER'];
        foreach ($calls as $tool => $arguments) {
            self::assertStringContainsString('admin.metadata', $this->toolError($tool, $arguments));
        }

        // A token that reads only sees them, and changes nothing.
        self::createUser('ada@example.com');
        self::getContainer()->get(RbacManagerInterface::class)->assign('ada@example.com', Permissions::SUPER_ADMIN_ROLE);
        $this->token = self::getContainer()->get(ApiKeyManager::class)->createPersonal('Assistant', 'ada@example.com', ApiKeyScope::Read, 30)->token;
        self::assertSame(self::MENU, $this->tool('get_block', ['block' => 'sales_menu'])['definition']);
        foreach (['save_block', 'delete_block'] as $tool) {
            $this->toolError($tool, $calls[$tool]);
        }
        self::assertSame(['sales_menu'], array_values(array_map(static fn ($block): string => $block->name, $this->blocks()->all())));
    }

    private function id(string $name): string
    {
        return $this->blocks()->find($name)->id ?? self::fail(\sprintf('No block "%s".', $name));
    }

    private function blocks(): BlockAdministration
    {
        return self::getContainer()->get(BlockAdministration::class);
    }

    private function layouts(): Layouts
    {
        return self::getContainer()->get(Layouts::class);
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
