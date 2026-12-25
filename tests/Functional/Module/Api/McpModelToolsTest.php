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
use App\Module\Dashboard\Contract\WorkspaceDashboardsInterface;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Tests\Support\SignsIn;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Changing an installed model through the MCP server, one change at a time (the second part of
 * phase 3 of docs/internal/mcp-plan.md, docs/mcp.md): objects, fields, forms, views, the
 * navigation and the roles' record permissions, as the admin pages change them; for whoever
 * administers the model (the roles: whoever manages them), and may change it.
 *
 * The builder role administers the model and manages the roles, reading and updating projects;
 * the clerk role does neither. A project object already exists.
 */
final class McpModelToolsTest extends WebTestCase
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
        $metadata->createObject('project', 'Project', 'Projects');
        $metadata->createField('project', 'name', 'text', 'Name', required: true);
        $container = self::getContainer();
        $container->get(PermissionSynchronizer::class)->syncAll();
        $roles = $container->get(WorkspaceRolesInterface::class);
        $roles->createRole('ROLE_BUILDER', 'Builder', [
            Permissions::ADMINISTER,
            Permissions::ROLES,
            Permissions::record('project', RecordAction::Read),
            Permissions::record('project', RecordAction::Update),
        ]);
        $roles->createRole('ROLE_CLERK', 'Clerk', []);
        $this->token = $container->get(ApiKeyManager::class)->create('Builder', 'ROLE_BUILDER', null, null)->token;
        $container->get(McpSwitch::class)->enable(true);
    }

    public function testAnObjectAndItsFields(): void
    {
        $task = $this->tool('create_object', ['name' => 'task', 'label' => 'Task', 'plural' => 'Tasks', 'icon' => 'check2-square']);
        self::assertSame(['task', 'Task', 'Tasks', 'check2-square', 'uuid', false], [$task['name'], $task['label'], $task['plural'], $task['icon'], $task['key'], $task['archived']]);
        self::assertStringContainsString('"task"', $this->toolError('create_object', ['name' => 'task', 'label' => 'Task', 'plural' => 'Tasks']));

        $task = $this->tool('add_field', ['object' => 'task', 'name' => 'title', 'type' => 'text', 'label' => 'Title', 'required' => true]);
        $task = $this->tool('add_field', ['object' => 'task', 'name' => 'priority', 'type' => 'select', 'label' => 'Priority', 'settings' => ['options' => [['value' => 'low', 'label' => 'Low'], ['value' => 'high', 'label' => 'High']]]]);
        $fields = array_column(self::list($task['fields']), null, 'name');
        self::assertSame('text', $fields['title']['type']);
        self::assertTrue($fields['title']['required']);
        self::assertSame(['low', 'high'], array_column(self::list(self::map($fields['priority']['settings'])['options']), 'value'));
        // Refusals in words, the type's included.
        self::assertStringContainsString('nothing', $this->toolError('add_field', ['object' => 'task', 'name' => 'xx', 'type' => 'nothing', 'label' => 'X']));
        self::assertStringContainsString('No object "none"', $this->toolError('add_field', ['object' => 'none', 'name' => 'xx', 'type' => 'text', 'label' => 'X']));

        $task = $this->tool('update_object', ['object' => 'task', 'plural' => 'To-dos', 'label_field' => 'title']);
        self::assertSame(['Task', 'To-dos', 'title'], [$task['label'], $task['plural'], $task['labelField']]);
        $task = $this->tool('update_field', ['object' => 'task', 'field' => 'priority', 'label' => 'Urgency', 'settings' => ['options' => [['value' => 'low', 'label' => 'Low'], ['value' => 'high', 'label' => 'High'], ['value' => 'urgent', 'label' => 'Urgent']]], 'restricted' => 'write']);
        $priority = array_column(self::list($task['fields']), null, 'name')['priority'];
        self::assertSame(['Urgency', 'write', ['low', 'high', 'urgent']], [$priority['label'], $priority['restricted'], array_column(self::list(self::map($priority['settings'])['options']), 'value')]);
        self::assertNull(array_column(self::list($this->tool('update_field', ['object' => 'task', 'field' => 'priority', 'restricted' => 'none'])['fields']), null, 'name')['priority']['restricted']);
        // The rules: added while the records follow them, taken away freely; one not given stays.
        $title = array_column(self::list($this->tool('update_field', ['object' => 'task', 'field' => 'title', 'required' => false, 'unique' => true])['fields']), null, 'name')['title'];
        self::assertSame([false, true], [$title['required'], $title['unique']]);
        $title = array_column(self::list($this->tool('update_field', ['object' => 'task', 'field' => 'title', 'unique' => false])['fields']), null, 'name')['title'];
        self::assertSame([false, false], [$title['required'], $title['unique']]);
        // The key may not read the tasks: the refusal says neither how many nor which.
        $records = self::getContainer()->get(RecordManagerInterface::class);
        foreach (['Hush', 'Hush', null] as $value) {
            $records->create(new RecordInput('task', ['title' => $value]));
        }
        self::assertSame('Field "title" cannot be unique: some records hold the same value, and the values of deleted records count too. Change them first.', $this->toolError('update_field', ['object' => 'task', 'field' => 'title', 'unique' => true]));
        self::assertSame('Field "title" cannot be required: some records have no value in it. Fill them in first.', $this->toolError('update_field', ['object' => 'task', 'field' => 'title', 'required' => true]));
        self::assertStringContainsString('no field "nothing"', $this->toolError('update_field', ['object' => 'task', 'field' => 'nothing', 'label' => 'X']));

        $task = $this->tool('archive_field', ['object' => 'task', 'field' => 'priority']);
        self::assertSame(['priority'], $task['archivedFields']);
        $task = $this->tool('archive_field', ['object' => 'task', 'field' => 'priority', 'archived' => false]);
        self::assertSame([], $task['archivedFields']);

        self::assertTrue($this->tool('archive_object', ['object' => 'task'])['archived']);
        $metadata = self::getContainer()->get(MetadataRegistryInterface::class);
        self::assertFalse($metadata->hasObject('task'));
        self::assertFalse($this->tool('archive_object', ['object' => 'task', 'archived' => false])['archived']);
        self::assertTrue($metadata->hasObject('task'));
    }

    public function testFormsAndViews(): void
    {
        self::assertSame([], $this->tool('get_form')['forms']);
        $form = $this->tool('save_form', ['form' => 'project_card', 'definition' => "label: Project card\nobject: project\nfields: [name]\n"]);
        self::assertSame(['project_card', 'Project card'], [$form['name'], $form['label']]);
        self::assertSame([['name' => 'project_card', 'label' => 'Project card']], $this->tool('get_form')['forms']);
        self::assertStringContainsString('fields: [name]', (string) self::scalar($this->tool('get_form', ['form' => 'project_card'])['definition']));
        self::assertStringContainsString('nothing', $this->toolError('save_form', ['form' => 'broken', 'definition' => "label: Broken\nobject: nothing\n"]));

        $view = $this->tool('save_view', ['object' => 'project', 'kind' => 'grid', 'name' => 'main', 'source' => "columns:\n  - name\n"]);
        self::assertTrue($view['default']);
        $views = self::list($this->tool('list_views', ['object' => 'project'])['views']);
        self::assertSame([['kind' => 'grid', 'name' => 'main', 'default' => true, 'source' => "columns:\n  - name\n"]], $views);
        self::assertStringContainsString('nothing', $this->toolError('save_view', ['object' => 'project', 'kind' => 'grid', 'name' => 'bad', 'source' => "columns:\n  - nothing\n"]));

        // Into the navigation, then out of the model.
        $this->tool('change_navigation', ['action' => 'add_section', 'name' => 'work', 'label' => 'Work']);
        $this->tool('change_navigation', ['action' => 'add_item', 'section' => 'work', 'target' => 'view:project/main']);
        $navigation = $this->tool('change_navigation', ['action' => 'add_item', 'section' => 'work', 'target' => 'form:project_card']);
        self::assertSame(['view:project/main', 'form:project_card'], self::list($navigation['sections'])[0]['items']);

        $this->tool('delete_view', ['object' => 'project', 'kind' => 'grid', 'name' => 'main']);
        self::assertSame([], $this->tool('list_views', ['object' => 'project'])['views']);
        $this->tool('delete_form', ['form' => 'project_card']);
        self::assertSame([], $this->tool('get_form')['forms']);
        self::assertStringContainsString('No form "project_card"', $this->toolError('get_form', ['form' => 'project_card']));
    }

    public function testTheNavigation(): void
    {
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('task', 'Task', 'Tasks');
        $metadata->createObject('note', 'Note', 'Notes');
        $navigation = $this->tool('get_navigation');
        self::assertSame([], $navigation['sections']);
        self::assertSame([], $navigation['hidden']);

        $this->tool('change_navigation', ['action' => 'add_section', 'name' => 'work', 'label' => 'Work']);
        $this->tool('change_navigation', ['action' => 'add_section', 'name' => 'admin', 'label' => 'Admin']);
        $this->tool('change_navigation', ['action' => 'add_item', 'section' => 'work', 'target' => 'object:project']);
        $this->tool('change_navigation', ['action' => 'add_item', 'section' => 'work', 'target' => 'object:task']);
        $this->tool('change_navigation', ['action' => 'move_item', 'target' => 'object:task', 'section' => 'admin', 'position' => 0]);
        $this->tool('change_navigation', ['action' => 'move_section', 'section' => 'admin', 'position' => 0]);
        $this->tool('change_navigation', ['action' => 'relabel_section', 'section' => 'work', 'label' => 'Our work']);
        self::getContainer()->get(WorkspaceDashboardsInterface::class)->create('load', ['label' => 'Load', 'tiles' => [['type' => 'number', 'label' => 'Tasks', 'object' => 'task']]]);
        $this->tool('change_navigation', ['action' => 'add_item', 'section' => 'work', 'target' => 'dashboard:load']);
        $navigation = $this->tool('change_navigation', ['action' => 'hide_object', 'target' => 'object:note']);
        self::assertSame([
            ['name' => 'admin', 'label' => 'Admin', 'items' => ['object:task']],
            ['name' => 'work', 'label' => 'Our work', 'items' => ['object:project', 'dashboard:load']],
        ], $navigation['sections']);
        self::assertSame(['note'], $navigation['hidden']);

        // Refusals: a placed object hidden, a target or a section unknown, an argument missing.
        self::assertStringContainsString('section', $this->toolError('change_navigation', ['action' => 'hide_object', 'target' => 'object:project']));
        self::assertStringContainsString('Nothing "object:nothing"', $this->toolError('change_navigation', ['action' => 'add_item', 'section' => 'work', 'target' => 'object:nothing']));
        self::assertStringContainsString('No section "none"', $this->toolError('change_navigation', ['action' => 'delete_section', 'section' => 'none']));
        self::assertStringContainsString('needs label', $this->toolError('change_navigation', ['action' => 'relabel_section', 'section' => 'work']));

        $this->tool('change_navigation', ['action' => 'remove_item', 'target' => 'object:task']);
        $this->tool('change_navigation', ['action' => 'show_object', 'target' => 'object:note']);
        $navigation = $this->tool('change_navigation', ['action' => 'delete_section', 'section' => 'admin']);
        self::assertSame(['work'], array_column(self::list($navigation['sections']), 'name'));
        self::assertSame([], $navigation['hidden']);
        self::assertSame(['note', 'task'], self::sorted($navigation['elsewhere']));
    }

    public function testTheRoles(): void
    {
        $roles = array_column(self::list($this->tool('list_roles')['roles']), null, 'role');
        self::assertSame(['project' => ['read', 'update']], self::map($roles['ROLE_BUILDER']['records']));
        self::assertSame([Permissions::ADMINISTER, Permissions::ROLES], self::sorted($roles['ROLE_BUILDER']['permissions']));
        self::assertFalse($roles['ROLE_SUPER_ADMIN']['editable']);

        $sales = $this->tool('save_role', ['role' => 'sales', 'description' => 'Sales', 'records' => ['project' => ['read']]]);
        self::assertSame(['ROLE_SALES', 'Sales', ['project' => ['read']]], [$sales['role'], $sales['description'], self::map($sales['records'])]);
        $sales = $this->tool('save_role', ['role' => 'ROLE_SALES', 'records' => ['project' => ['read', 'update']]]);
        self::assertSame(['project' => ['read', 'update']], self::map($sales['records']));
        self::assertSame('Sales', $sales['description']);

        // Only what you hold, and only a role giving no more than you hold.
        self::assertStringContainsString('record.project.delete', $this->toolError('save_role', ['role' => 'ROLE_SALES', 'records' => ['project' => ['delete']]]));
        self::assertStringContainsString('ROLE_SUPER_ADMIN', $this->toolError('save_role', ['role' => 'ROLE_SUPER_ADMIN', 'records' => ['project' => []]]));
        $roles = self::getContainer()->get(WorkspaceRolesInterface::class);
        $roles->createRole('ROLE_AUDITOR', null, [Permissions::HISTORY]);
        self::assertStringContainsString('more than you do', $this->toolError('save_role', ['role' => 'ROLE_AUDITOR', 'records' => ['project' => ['read']]]));

        // Its other permissions stay.
        $roles->setPermissions('ROLE_SALES', [...$roles->permissionsOf('ROLE_SALES'), Permissions::ROLES]);
        $sales = $this->tool('save_role', ['role' => 'ROLE_SALES', 'records' => ['project' => []]]);
        self::assertSame([], self::map($sales['records']));
        self::assertSame([Permissions::ROLES], $sales['permissions']);

        // Roles need admin.roles, not admin.metadata.
        $roles->setPermissions('ROLE_CLERK', [Permissions::ADMINISTER]);
        $this->token = self::getContainer()->get(ApiKeyManager::class)->create('Clerk', 'ROLE_CLERK', null, null)->token;
        self::assertStringContainsString('admin.roles', $this->toolError('list_roles', []));
        $this->tool('list_views', ['object' => 'project']);
    }

    public function testOnlyWhoMayChangeTheModel(): void
    {
        $this->token = self::getContainer()->get(ApiKeyManager::class)->create('Clerk', 'ROLE_CLERK', null, null)->token;
        self::assertStringContainsString('admin.metadata', $this->toolError('create_object', ['name' => 'task', 'label' => 'Task', 'plural' => 'Tasks']));
        self::assertStringContainsString('admin.metadata', $this->toolError('get_navigation', []));

        // A member's token reading only: the model read, not changed.
        self::createUser(self::MEMBER);
        foreach (['ROLE_BUILDER', Permissions::API_TOKENS] as $item) {
            self::getContainer()->get(RbacManagerInterface::class)->assign(self::MEMBER, $item);
        }
        $this->token = self::getContainer()->get(ApiKeyManager::class)->createPersonal('Reader', self::MEMBER, ApiKeyScope::Read, 30)->token;
        self::assertSame([], $this->tool('get_navigation')['sections']);
        self::assertNotEmpty($this->tool('list_roles')['roles']);
        foreach ([
            'create_object' => ['name' => 'task', 'label' => 'Task', 'plural' => 'Tasks'],
            'update_field' => ['object' => 'project', 'field' => 'name', 'label' => 'Title'],
            'change_navigation' => ['action' => 'add_section', 'name' => 'work', 'label' => 'Work'],
            'save_role' => ['role' => 'ROLE_SALES'],
        ] as $tool => $arguments) {
            self::assertStringContainsString('may not change the model', $this->toolError($tool, $arguments));
        }
        self::assertFalse(self::getContainer()->get(MetadataRegistryInterface::class)->hasObject('task'));

        // Their write token changes it.
        $this->token = self::getContainer()->get(ApiKeyManager::class)->createPersonal('Writer', self::MEMBER, ApiKeyScope::Write, 30)->token;
        $this->tool('create_object', ['name' => 'task', 'label' => 'Task', 'plural' => 'Tasks']);
        self::assertTrue(self::getContainer()->get(MetadataRegistryInterface::class)->hasObject('task'));
    }

    /**
     * @return list<mixed>
     */
    private static function sorted(mixed $value): array
    {
        self::assertIsArray($value);
        $value = array_values($value);
        sort($value);

        return $value;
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
