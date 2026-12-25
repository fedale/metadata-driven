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
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Package\Application\Draft\PackageDrafts;
use App\Module\Package\Application\PackageInstaller;
use App\Module\Package\UI\Mcp\PlatformGuide;
use App\Module\Rule\Contract\RuleJson;
use App\Module\User\Application\Deletion\AccountDeletion;
use App\Tests\Support\ExamplePackage;
use App\Tests\Support\SignsIn;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Building the model through the MCP server (phase 3 of docs/internal/mcp-plan.md, docs/mcp.md):
 * the platform described, a draft package written, validated, previewed and installed, the
 * design_app prompt; for whoever administers the model, and may change it.
 *
 * The builder role administers the model; the clerk role does not. A project object already
 * exists.
 */
final class McpModelTest extends WebTestCase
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
        $metadata->createObject('project', 'Project', 'Projects');
        $metadata->createField('project', 'name', 'text', 'Name', required: true);
        $container = self::getContainer();
        $container->get(PermissionSynchronizer::class)->syncAll();
        $roles = $container->get(WorkspaceRolesInterface::class);
        $roles->createRole('ROLE_BUILDER', 'Builder', [Permissions::ADMINISTER]);
        $roles->createRole('ROLE_CLERK', 'Clerk', []);
        $this->token = $container->get(ApiKeyManager::class)->create('Builder', 'ROLE_BUILDER', null, null)->token;
        $container->get(McpSwitch::class)->enable(true);
    }

    public function testThePlatformDescribed(): void
    {
        $platform = $this->tool('describe_platform');
        self::assertIsString($platform['format']);
        self::assertStringContainsString('metadata-driven/v2', $platform['format']);
        $types = self::map($platform['fieldTypes']);
        self::assertArrayHasKey('status', $types);
        self::assertArrayHasKey('transitions', self::map(self::map($types['status'])['settings']));
        self::assertArrayHasKey('Object', self::map($platform['schemas']));
        // What the schemas leave open: how these are written.
        self::assertStringContainsString('md-columns', (string) self::scalar($platform['views']));
        self::assertStringContainsString('service_fields', (string) self::scalar($platform['forms']));
        self::assertStringContainsString('search_records', (string) self::scalar($platform['workflows']));
        self::assertArrayHasKey('package.yaml', self::map($platform['example']));
        self::assertSame(['project'], self::map($platform['workspace'])['objects']);

        $contents = self::list($this->rpc('resources/read', ['uri' => 'metadata-driven://platform'])['contents']);
        self::assertStringContainsString('"fieldTypes"', (string) self::scalar($contents[0]['text']));
    }

    public function testTheExampleBuiltInstalled(): void
    {
        $written = $this->tool('write_draft', ['draft' => 'acme/crm', 'files' => PlatformGuide::EXAMPLE]);
        self::assertSame(array_keys(PlatformGuide::EXAMPLE), array_values(array_filter(array_keys(PlatformGuide::EXAMPLE), static fn (string $path): bool => \in_array($path, (array) $written['files'], true))));
        self::assertSame(['valid' => true, 'problems' => []], $this->tool('validate_draft', ['draft' => 'acme/crm']));

        $preview = $this->tool('preview_draft', ['draft' => 'acme/crm']);
        self::assertTrue($preview['installable'], json_encode($preview, \JSON_THROW_ON_ERROR));
        $wouldMake = self::map($preview['would_make']);
        self::assertSame(['company', 'contact', 'deal'], $wouldMake['objects']);
        self::assertSame(1, $wouldMake['records']);
        self::assertSame(['ROLE_SALES'], $wouldMake['roles']);
        self::assertSame(['company_card'], $wouldMake['forms']);
        self::assertSame(['pipeline'], $wouldMake['dashboards']);
        self::assertSame(['Announce a won deal', 'Check a won deal'], $wouldMake['workflows']);
        // Rolled back.
        self::assertFalse(self::getContainer()->get(MetadataRegistryInterface::class)->hasObject('deal'));

        $installed = self::map($this->tool('install_draft', ['draft' => 'acme/crm'])['installed']);
        self::assertSame('acme/crm 1.0.0', $installed['package']);
        self::assertTrue(self::getContainer()->get(MetadataRegistryInterface::class)->hasObject('deal'));
        self::assertContains('acme/crm 1.0.0', (array) self::map($this->tool('describe_platform')['workspace'])['packages']);

        // Once only: the workspace says why not.
        $again = $this->tool('preview_draft', ['draft' => 'acme/crm']);
        self::assertFalse($again['installable']);
        self::assertStringContainsString('already installed', self::lines($again['problems']));
        self::assertStringContainsString('refuses the install', $this->toolError('install_draft', ['draft' => 'acme/crm']));
        // The draft stays, until deleted.
        self::assertSame(['acme/crm'], array_column(self::list($this->tool('list_drafts')['drafts']), 'name'));
        $this->tool('delete_draft', ['draft' => 'acme/crm']);
        self::assertSame([], $this->tool('list_drafts')['drafts']);
    }

    public function testProblemsNamedByFile(): void
    {
        $this->tool('write_draft', ['draft' => 'acme/crm', 'files' => [
            'package.yaml' => str_replace('id: acme/crm', 'id: acme/other', PlatformGuide::EXAMPLE['package.yaml']),
            'objects/project.yaml' => str_replace(['acme.company', 'company', 'Company', 'Companies'], ['acme.project', 'project', 'Project', 'Projects'], PlatformGuide::EXAMPLE['objects/company.yaml']),
            'translations/nothing.yaml' => "format: metadata-driven/v2\nkind: Translations\n",
        ]]);
        $problems = self::lines($this->tool('validate_draft', ['draft' => 'acme/crm'])['problems']);
        self::assertStringContainsString('package.yaml: id: The manifest\'s id is the draft\'s name', $problems);
        self::assertStringContainsString('translations/nothing.yaml: No pattern of the manifest\'s spec.resources matches this file', $problems);

        // Valid, but this workspace has a project already.
        $this->tool('write_draft', ['draft' => 'acme/crm', 'files' => ['package.yaml' => PlatformGuide::EXAMPLE['package.yaml'], 'translations/nothing.yaml' => null]]);
        self::assertTrue($this->tool('validate_draft', ['draft' => 'acme/crm'])['valid']);
        $preview = $this->tool('preview_draft', ['draft' => 'acme/crm']);
        self::assertFalse($preview['installable']);
        self::assertStringContainsString('objects/project.yaml: spec.name: This instance already has an object "project".', self::lines($preview['problems']));

        $files = self::map($this->tool('get_draft', ['draft' => 'acme/crm', 'paths' => ['objects/project.yaml']])['files']);
        self::assertSame(['objects/project.yaml'], array_keys($files));
        self::assertStringContainsString('name: project', (string) self::scalar($files['objects/project.yaml']));

        self::assertStringContainsString('no package name', $this->toolError('write_draft', ['draft' => 'Acme CRM', 'files' => []]));
        self::assertStringContainsString('no path of a package\'s file', $this->toolError('write_draft', ['draft' => 'acme/crm', 'files' => ['../etc/passwd' => 'x']]));
        self::assertStringContainsString('no path of a package\'s file', $this->toolError('write_draft', ['draft' => 'acme/crm', 'files' => ['objects/deep/x.yaml' => 'x']]));
        self::assertStringContainsString('no draft "acme/none"', $this->toolError('validate_draft', ['draft' => 'acme/none']));
    }

    public function testOnlyWhoAdministersTheModel(): void
    {
        $this->tool('write_draft', ['draft' => 'acme/crm', 'files' => ['package.yaml' => PlatformGuide::EXAMPLE['package.yaml']]]);

        // Another key: drafts of its own, none of the first's.
        $other = self::getContainer()->get(ApiKeyManager::class)->create('Other builder', 'ROLE_BUILDER', null, null)->token;
        [$mine, $this->token] = [$this->token, $other];
        self::assertSame([], $this->tool('list_drafts')['drafts']);
        $this->toolError('get_draft', ['draft' => 'acme/crm']);

        // A role without admin.metadata: nothing; describing the platform, still.
        $this->token = self::getContainer()->get(ApiKeyManager::class)->create('Clerk', 'ROLE_CLERK', null, null)->token;
        self::assertStringContainsString('admin.metadata', $this->toolError('list_drafts', []));
        self::assertStringContainsString('admin.metadata', $this->toolError('write_draft', ['draft' => 'acme/crm', 'files' => []]));
        // The platform, not the workspace's names.
        $platform = $this->tool('describe_platform');
        self::assertArrayHasKey('fieldTypes', $platform);
        self::assertArrayNotHasKey('workspace', $platform);
        self::assertStringNotContainsString('project', (string) self::scalar(self::list($this->rpc('resources/read', ['uri' => 'metadata-driven://platform'])['contents'])[0]['text']));

        // A member's token reading only: their drafts read, none written.
        self::createUser(self::MEMBER);
        foreach (['ROLE_BUILDER', Permissions::API_TOKENS] as $item) {
            self::getContainer()->get(RbacManagerInterface::class)->assign(self::MEMBER, $item);
        }
        $this->token = self::getContainer()->get(ApiKeyManager::class)->createPersonal('Reader', self::MEMBER, ApiKeyScope::Read, 30)->token;
        self::assertSame([], $this->tool('list_drafts')['drafts']);
        self::assertStringContainsString('may not change the model', $this->toolError('write_draft', ['draft' => 'acme/crm', 'files' => []]));

        // Their write token: the member's drafts, whatever token connects them.
        $this->token = self::getContainer()->get(ApiKeyManager::class)->createPersonal('Writer', self::MEMBER, ApiKeyScope::Write, 30)->token;
        $this->tool('write_draft', ['draft' => 'acme/hr', 'files' => ['package.yaml' => 'x']]);
        $this->token = self::getContainer()->get(ApiKeyManager::class)->createPersonal('Reader 2', self::MEMBER, ApiKeyScope::Read, 30)->token;
        self::assertSame(['acme/hr'], array_column(self::list($this->tool('list_drafts')['drafts']), 'name'));

        // Gone with the account.
        self::getContainer()->get(AccountDeletion::class)->deleteByAdmin(self::MEMBER);
        self::assertSame([], self::getContainer()->get(PackageDrafts::class)->owned(self::MEMBER));
        $this->token = $mine;
        self::assertSame(['acme/crm'], array_column(self::list($this->tool('list_drafts')['drafts']), 'name'));
    }

    public function testAnInstalledPackageExportedChangedAndPreviewed(): void
    {
        $this->tool('write_draft', ['draft' => 'acme/crm', 'files' => PlatformGuide::EXAMPLE]);
        // Not installed yet: nothing to export, nothing to upgrade.
        self::assertStringContainsString('No package "acme/crm" is installed', $this->toolError('export_draft', ['package' => 'acme/crm']));
        $preview = $this->tool('preview_upgrade', ['draft' => 'acme/crm']);
        self::assertSame([false, null], [$preview['upgradable'], $preview['from']]);
        self::assertStringContainsString('is not installed', self::lines($preview['problems']));
        $this->tool('install_draft', ['draft' => 'acme/crm']);

        // Its draft is still there; its seed holds records the builder may not read.
        self::assertStringContainsString('You already have a draft', $this->toolError('export_draft', ['package' => 'acme/crm']));
        self::assertStringContainsString('records of "company" (seeds/company.yaml), which you may not read', $this->toolError('export_draft', ['package' => 'acme/crm', 'replace' => true]));
        self::getContainer()->get(RbacManagerInterface::class)->addChild('ROLE_BUILDER', 'record.company.read');

        // Untouched, it comes back as it is.
        $this->tool('write_draft', ['draft' => 'acme/crm', 'files' => ['views/lost.form.main.yaml' => 'x']]);
        $exported = $this->tool('export_draft', ['package' => 'acme/crm', 'replace' => true]);
        self::assertSame(['1.0.0', [], [], []], [$exported['installed_version'], $exported['changed_here'], $exported['left_out'], $exported['problems']]);
        // The navigation in a file named after the package.
        self::assertEqualsCanonicalizing(str_replace('navigation/acme.yaml', 'navigation/crm.yaml', array_keys(PlatformGuide::EXAMPLE)), $exported['files']);
        self::assertStringContainsString('1.0.0 is not newer', self::lines($this->tool('preview_upgrade', ['draft' => 'acme/crm'])['problems']));
        $this->setVersion('1.0.1');
        self::assertSame(['upgradable' => true, 'from' => '1.0.0', 'to' => '1.0.1', 'changes' => [], 'conflicts' => [], 'problems' => []], $this->tool('preview_upgrade', ['draft' => 'acme/crm']));

        // Changed by hand: in the next export, or left out of it.
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->relabelObject('deal', 'Opportunity', 'Opportunities');
        $metadata->createField('deal', 'priority', 'text', 'Priority');
        $exported = $this->tool('export_draft', ['package' => 'acme/crm', 'replace' => true]);
        self::assertSame(['objects/deal.yaml: change object acme.deal'], $exported['changed_here']);
        self::assertSame(['deal.priority'], $exported['left_out']);
        $deal = $this->draftFile('objects/deal.yaml');
        self::assertStringContainsString('label: Opportunity', $deal);
        self::assertStringNotContainsString('priority', $deal);

        // A field more: a minor version, and nothing changed by the preview.
        $this->tool('write_draft', ['draft' => 'acme/crm', 'files' => ['objects/deal.yaml' => $deal."    - { id: acme.deal.source, name: source, type: text, label: Source }\n"]]);
        $this->setVersion('1.0.1');
        self::assertStringContainsString('an addition needs a new minor version', self::lines($this->tool('preview_upgrade', ['draft' => 'acme/crm'])['problems']));
        $this->setVersion('1.1.0');
        $preview = $this->tool('preview_upgrade', ['draft' => 'acme/crm']);
        self::assertTrue($preview['upgradable'], json_encode($preview, \JSON_THROW_ON_ERROR));
        self::assertSame(['objects/deal.yaml: add field acme.deal.source'], $preview['changes']);
        self::assertFalse(self::getContainer()->get(MetadataRegistryInterface::class)->getObject('deal')->hasField('source'));
        self::assertContains('acme/crm 1.0.0', (array) self::map($this->tool('describe_platform')['workspace'])['packages']);

        // Under the name of the field added by hand: refused.
        $this->tool('write_draft', ['draft' => 'acme/crm', 'files' => ['objects/deal.yaml' => $deal."    - { id: acme.deal.priority, name: priority, type: text, label: Priority }\n"]]);
        $preview = $this->tool('preview_upgrade', ['draft' => 'acme/crm']);
        self::assertFalse($preview['upgradable']);
        self::assertStringContainsString('already has a field "priority" of this instance', self::lines($preview['problems']));

        // What both changed: the two versions of it.
        $this->tool('write_draft', ['draft' => 'acme/crm', 'files' => ['objects/deal.yaml' => str_replace('label: Opportunity', 'label: Sale', $deal)]]);
        $preview = $this->tool('preview_upgrade', ['draft' => 'acme/crm']);
        self::assertFalse($preview['upgradable']);
        $conflict = self::list($preview['conflicts'])[0];
        self::assertSame('object:acme.deal', $conflict['item']);
        self::assertStringContainsString('label: Opportunity', (string) self::scalar($conflict['here']));
        self::assertStringContainsString('label: Sale', (string) self::scalar($conflict['new']));
    }

    public function testAPackageUpgradedToItsDraft(): void
    {
        $this->tool('write_draft', ['draft' => 'acme/crm', 'files' => PlatformGuide::EXAMPLE]);
        self::assertStringContainsString('is not installed', $this->toolError('upgrade_draft', ['draft' => 'acme/crm']));
        $this->tool('install_draft', ['draft' => 'acme/crm']);
        self::getContainer()->get(RbacManagerInterface::class)->addChild('ROLE_BUILDER', 'record.company.read');
        self::getContainer()->get(MetadataManagerInterface::class)->relabelObject('deal', 'Opportunity', 'Opportunities');

        $deal = str_replace('label: Deal', 'label: Sale', PlatformGuide::EXAMPLE['objects/deal.yaml'])."\n    - { id: acme.deal.source, name: source, type: text, label: Source }\n";
        $this->tool('write_draft', ['draft' => 'acme/crm', 'files' => ['objects/deal.yaml' => $deal]]);
        $this->setVersion('1.1.0');
        self::assertStringContainsString('Nothing was upgraded, the person has to choose: "object:acme.deal"', $this->toolError('upgrade_draft', ['draft' => 'acme/crm']));
        self::assertStringContainsString('choices', $this->toolError('upgrade_draft', ['draft' => 'acme/crm', 'choices' => ['object:acme.deal' => 'mine']]));
        self::assertFalse(self::getContainer()->get(MetadataRegistryInterface::class)->getObject('deal')->hasField('source'));

        $upgraded = $this->tool('upgrade_draft', ['draft' => 'acme/crm', 'choices' => ['object:acme.deal' => 'here']]);
        self::assertSame(['upgraded' => 'acme/crm 1.1.0', 'from' => '1.0.0', 'changes' => ['objects/deal.yaml: add field acme.deal.source'], 'kept' => ['objects/deal.yaml: change object acme.deal']], $upgraded);
        $object = self::getContainer()->get(MetadataRegistryInterface::class)->getObject('deal');
        self::assertSame(['Opportunity', true], [$object->labelSingular, $object->hasField('source')]);
        // Upgraded again from its export: the draft is the installed package's next version still.
        $this->tool('export_draft', ['package' => 'acme/crm', 'replace' => true]);
        $this->setVersion('1.1.1');
        self::assertTrue($this->tool('preview_upgrade', ['draft' => 'acme/crm'])['upgradable']);

        $this->token = self::getContainer()->get(ApiKeyManager::class)->create('Clerk', 'ROLE_CLERK', null, null)->token;
        self::assertStringContainsString('admin.metadata', $this->toolError('upgrade_draft', ['draft' => 'acme/crm']));
    }

    public function testThePreviewTellsOfRecordsToWhoMayReadThemAll(): void
    {
        $this->tool('write_draft', ['draft' => 'acme/crm', 'files' => PlatformGuide::EXAMPLE]);
        $this->tool('install_draft', ['draft' => 'acme/crm']);

        $this->setVersion('1.0.1');
        $preview = $this->tool('preview_upgrade', ['draft' => 'acme/crm']);
        self::assertSame([false, '1.0.0', [], []], [$preview['upgradable'], $preview['from'], $preview['changes'], $preview['conflicts']]);
        self::assertStringContainsString('records of "company" (seeds/company.yaml), which you may not read', self::lines($preview['problems']));
        self::getContainer()->get(RbacManagerInterface::class)->addChild('ROLE_BUILDER', 'record.company.read');
        // Some of them only: as none.
        $policies = self::getContainer()->get(RecordPoliciesInterface::class);
        $policies->save(new RecordPolicy('ROLE_BUILDER', 'company', RecordAction::Read, RuleJson::decodeString('{"field":"industry","op":"eq","value":"retail"}')));
        self::assertStringContainsString('or not all of them', $this->toolError('export_draft', ['package' => 'acme/crm', 'replace' => true]));
        self::assertStringContainsString('or not all of them', self::lines($this->tool('preview_upgrade', ['draft' => 'acme/crm'])['problems']));
        self::getContainer()->get(RecordPoliciesInterface::class)->remove('ROLE_BUILDER', 'company', RecordAction::Read);
        self::assertTrue($this->tool('preview_upgrade', ['draft' => 'acme/crm'])['upgradable']);
    }

    public function testOnlyAPackageOfADraftIsExported(): void
    {
        self::getContainer()->get(PackageInstaller::class)->install(ExamplePackage::package(), ExamplePackage::DIRECTORY);

        self::assertStringContainsString('was not installed from a draft', $this->toolError('export_draft', ['package' => 'acme/shop']));

        $this->token = self::getContainer()->get(ApiKeyManager::class)->create('Clerk', 'ROLE_CLERK', null, null)->token;
        self::assertStringContainsString('admin.metadata', $this->toolError('export_draft', ['package' => 'acme/shop']));
        self::assertStringContainsString('admin.metadata', $this->toolError('preview_upgrade', ['draft' => 'acme/shop']));
    }

    public function testAnApplicationNeedsModelWrite(): void
    {
        self::getContainer()->get(OAuthApps::class)->enable(true);
        self::signIn($this->client, self::MEMBER, ['ROLE_BUILDER', Permissions::API_TOKENS]);
        $this->client->request('POST', '/oauth/register', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'client_name' => 'Test assistant',
            'redirect_uris' => [self::REDIRECT],
            'token_endpoint_auth_method' => 'none',
        ], \JSON_THROW_ON_ERROR));
        $clientId = (string) self::scalar(self::map(json_decode((string) $this->client->getResponse()->getContent(), true))['client_id']);

        $this->token = $this->allow($clientId, 'records:write');
        self::assertStringContainsString('model:write', $this->toolError('write_draft', ['draft' => 'acme/crm', 'files' => []]));

        $this->token = $this->allow($clientId, 'model:write');
        $this->tool('write_draft', ['draft' => 'acme/crm', 'files' => ['package.yaml' => PlatformGuide::EXAMPLE['package.yaml']]]);
        // Reading the records comes with it.
        $this->tool('list_objects');
    }

    public function testTheDesignAppPrompt(): void
    {
        $prompts = self::list($this->rpc('prompts/list', [])['prompts']);
        self::assertSame(['design_app'], array_column($prompts, 'name'));

        $prompt = $this->rpc('prompts/get', ['name' => 'design_app', 'arguments' => ['about' => 'a CRM for a small agency']]);
        $message = self::list($prompt['messages'])[0];
        self::assertSame('user', $message['role']);
        $text = (string) self::scalar(self::map($message['content'])['text']);
        self::assertStringStartsWith('The application: a CRM for a small agency', $text);
        self::assertStringContainsString('describe_platform', $text);
        self::assertStringContainsString('install_draft', $text);

        $this->client->request('POST', '/mcp', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token, 'CONTENT_TYPE' => 'application/json'], content: '{"jsonrpc": "2.0", "id": 1, "method": "prompts/get", "params": {"name": "nothing"}}');
        $error = self::map(self::map(json_decode((string) $this->client->getResponse()->getContent(), true))['error']);
        self::assertSame(-32602, $error['code']);
    }

    private function draftFile(string $path): string
    {
        return (string) self::scalar(self::map($this->tool('get_draft', ['draft' => 'acme/crm', 'paths' => [$path]])['files'])[$path]);
    }

    private function setVersion(string $version): void
    {
        $this->tool('write_draft', ['draft' => 'acme/crm', 'files' => ['package.yaml' => (string) preg_replace('/^  version: .*$/m', '  version: '.$version, $this->draftFile('package.yaml'))]]);
    }

    /**
     * The member allows the application with $scope: its access token.
     */
    private function allow(string $clientId, string $scope): string
    {
        $verifier = str_repeat('verifier', 8);
        $crawler = $this->client->request('GET', '/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'scope' => $scope,
            'state' => 'state-1',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'resource' => 'http://localhost/mcp',
        ]));
        self::assertResponseIsSuccessful();
        if (str_contains($scope, 'model:write')) {
            self::assertStringContainsString('Change the workspace\'s model', $crawler->filter('ul')->text());
        }
        $this->client->submit($crawler->selectButton('Allow')->form());
        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $query);
        $this->client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $query['code'] ?? '', 'redirect_uri' => self::REDIRECT, 'client_id' => $clientId, 'code_verifier' => $verifier]);
        self::assertResponseIsSuccessful();

        return (string) self::scalar(self::map(json_decode((string) $this->client->getResponse()->getContent(), true))['access_token']);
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

    private static function lines(mixed $value): string
    {
        self::assertIsArray($value);

        return implode("\n", array_map(static fn (mixed $line): string => (string) self::scalar($line), $value));
    }

    private static function scalar(mixed $value): string|int|float|bool|null
    {
        self::assertTrue(null === $value || \is_scalar($value));

        return $value;
    }
}
