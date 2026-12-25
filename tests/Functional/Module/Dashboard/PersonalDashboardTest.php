<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Dashboard;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Dashboard\Application\PersonalDashboards;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Repository\PersonalDashboardRepository;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

/**
 * The dashboards a member makes for themselves: with what they may read, and for nobody else.
 *
 * ada, the member, reads the deals but not their cost, and not the salaries at all.
 */
final class PersonalDashboardTest extends WebTestCase
{
    use SignsIn;

    private const string MEMBER = 'ada@example.com';

    private const string DEALS = "label: My deals\ntiles: [{ type: number, label: Deals, object: deal }]";

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $container = self::getContainer();
        $metadata = $container->get(MetadataManagerInterface::class);
        $metadata->createObject('salary', 'Salary', 'Salaries');
        $metadata->createField('salary', 'gross', 'number', 'Gross');
        $metadata->createObject('deal', 'Deal', 'Deals');
        $metadata->createField('deal', 'name', 'text', 'Name');
        $metadata->createField('deal', 'cost', 'number', 'Cost');
        $metadata->createField('deal', 'paid_from', 'relation', 'Paid from', settings: ['target' => 'salary']);
        $metadata->restrictField('deal', 'cost', FieldRestriction::Read);
        $container->get(RecordManagerInterface::class)->create(new RecordInput('deal', ['name' => 'Chairs', 'cost' => 12]));
        $container->get(PermissionSynchronizer::class)->syncAll();
        $roles = $container->get(WorkspaceRolesInterface::class);
        $roles->createRole('ROLE_READER', null, [Permissions::record('deal', RecordAction::Read)]);
        $roles->createRole('ROLE_MAKER', null, [Permissions::record('deal', RecordAction::Read), Permissions::PERSONAL_DASHBOARDS]);
    }

    public function testAMemberMakesChangesAndDeletesTheirOwn(): void
    {
        self::signIn($this->client, self::MEMBER, ['ROLE_MAKER']);
        $this->client->request('GET', '/');
        self::assertAnySelectorTextContains('.md-side-nav__item', 'Dashboards');
        $crawler = $this->client->request('GET', '/dashboards');
        self::assertSelectorTextContains('#dashboards-mine', 'Mine');
        self::assertSelectorNotExists('a[href="/admin/dashboards/new"]');
        $this->client->click($crawler->selectLink('New personal dashboard')->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[name="dashboard[name]"]');
        self::assertSelectorTextNotContains('.md-code', 'roles');

        $this->client->submitForm('Save', ['dashboard[definition]' => self::DEALS]);
        $edit = (string) $this->client->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('~^/dashboards/mine/'.Dashboard::PERSONAL.'$~', $edit);
        $crawler = $this->client->followRedirect();
        $page = (string) $crawler->filter('.md-form-editor__open')->attr('href');
        self::assertSame(str_replace('/dashboards/mine/', '/d/', $edit), $page);

        $crawler = $this->client->request('GET', $page);
        self::assertSelectorTextSame('h1', 'My deals');
        self::assertSame($edit, $crawler->selectLink('Edit')->attr('href'));
        self::assertSelectorTextSame('.md-side-nav__child--current', 'My deals');
        $this->client->request('GET', $page.'/tiles/1');
        self::assertSelectorTextContains('turbo-frame', '1');
        $this->client->request('GET', $page.'/tiles/1/records');
        self::assertSelectorTextContains('main', 'Chairs');

        $this->client->request('GET', $edit);
        $this->client->submitForm('Save', ['dashboard[definition]' => "label: Deals I follow\ntiles: [{ type: records, label: All of them, object: deal, fields: [name] }]"]);
        self::assertResponseRedirects($edit, 303);
        $this->client->request('GET', '/dashboards');
        self::assertSelectorTextSame('.md-tile__label', 'Deals I follow');
        $this->client->request('GET', $page.'/tiles/1/export.csv');
        self::assertStringContainsString('deals-i-follow-all-of-them.csv', (string) $this->client->getResponse()->headers->get('Content-Disposition'));

        $this->client->request('GET', $edit);
        $this->client->submitForm('Delete dashboard');
        self::assertResponseRedirects('/dashboards', 303);
        $this->client->request('GET', $page);
        self::assertResponseStatusCodeSame(404);
    }

    public function testNobodyElseFindsIt(): void
    {
        self::signIn($this->client, self::MEMBER, ['ROLE_MAKER']);
        $id = $this->create(self::DEALS);

        foreach ([['bob@example.com', 'ROLE_MAKER'], ['admin@example.com', Permissions::SUPER_ADMIN_ROLE]] as [$email, $role]) {
            self::signIn($this->client, $email, [$role]);
            $crawler = $this->client->request('GET', '/dashboards');
            self::assertStringNotContainsString('My deals', $crawler->html());
            foreach (['/d/'.$id, '/d/'.$id.'/tiles/1', '/d/'.$id.'/tiles/1/records', '/d/'.$id.'/tiles/1/export.csv', '/dashboards/mine/'.$id] as $url) {
                $this->client->request('GET', $url);
                self::assertResponseStatusCodeSame(404, $url);
            }
            foreach (['/dashboards/mine/'.$id, '/dashboards/mine/'.$id.'/delete'] as $url) {
                $this->client->request('POST', $url);
                self::assertResponseStatusCodeSame(404, $url);
            }
        }
        // Nor among the workspace's, which the administrators manage.
        $crawler = $this->client->request('GET', '/admin/dashboards');
        self::assertStringNotContainsString('My deals', $crawler->html());
        self::assertCount(1, self::getContainer()->get(PersonalDashboardRepository::class)->ownedBy(self::MEMBER));
    }

    public function testItTakesThePermission(): void
    {
        self::signIn($this->client, self::MEMBER, ['ROLE_MAKER']);
        $id = $this->create(self::DEALS);
        self::getContainer()->get(WorkspaceRolesInterface::class)->setPermissions('ROLE_MAKER', [Permissions::record('deal', RecordAction::Read)]);

        $this->client->request('GET', '/dashboards');
        self::assertSelectorNotExists('#dashboards-mine');
        foreach (['/dashboards/mine/new' => 403, '/dashboards/mine/'.$id => 404, '/d/'.$id => 404] as $url => $status) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame($status, $url);
        }
        $this->client->request('POST', '/dashboards/mine/new/preview', ['definition' => self::DEALS]);
        self::assertResponseStatusCodeSame(403);

        // Back with the permission.
        self::getContainer()->get(WorkspaceRolesInterface::class)->setPermissions('ROLE_MAKER', [Permissions::record('deal', RecordAction::Read), Permissions::PERSONAL_DASHBOARDS]);
        $this->client->request('GET', '/d/'.$id);
        self::assertResponseIsSuccessful();
    }

    public function testTheEditorKnowsOnlyWhatTheMemberMayRead(): void
    {
        self::signIn($this->client, self::MEMBER, ['ROLE_MAKER']);
        $crawler = $this->client->request('GET', '/dashboards/mine/new');
        $catalogue = json_decode((string) $crawler->filter('[data-dashboard-editor-catalogue-value]')->attr('data-dashboard-editor-catalogue-value'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($catalogue);
        self::assertNull($catalogue['roles']);
        self::assertIsArray($catalogue['objects']);
        self::assertSame(['deal'], array_keys($catalogue['objects']));
        foreach (['salary', 'Salaries', 'cost', 'Cost', 'paid_from', 'ROLE_'] as $hidden) {
            self::assertStringNotContainsString($hidden, $crawler->filter('main')->html(), $hidden);
        }
        self::assertSame(['object:deal'], array_values(array_filter($crawler->filter('#dashboard-from option')->each(static fn (Crawler $option): string => (string) $option->attr('value')))));

        // A proposal has none of it, and one for the rest is not found, as for what is not there.
        $crawler = $this->client->request('GET', '/dashboards/mine/new?from=object:deal');
        self::assertStringNotContainsString('cost', $crawler->filter('textarea')->text());
        foreach (['object:salary', 'object:nothing', 'form:nothing'] as $from) {
            $this->client->request('GET', '/dashboards/mine/new?from='.$from);
            self::assertResponseStatusCodeSame(404);
        }

        // The same words for what may not be read and for what is not there.
        foreach ([
            '{ type: number, label: N, object: %s }' => ['salary', 'nothing', 'there is no object "%s"'],
            '{ type: number, label: N, object: deal, value: sum.%s }' => ['cost', 'nothing', '"deal" has no field "%s"'],
            '{ type: number, label: N, object: deal, filters: [{ field: %s, operator: gt, value: 1 }] }' => ['cost', 'nothing', '"deal" has no field "%s"'],
            '{ type: table, label: N, object: deal, group_by: %s.gross }' => ['paid_from', 'nothing', '"deal" has no field "%s"'],
        ] as $tile => [$unreadable, $absent, $error]) {
            foreach ([$unreadable, $absent] as $name) {
                $definition = "label: Mine\ntiles: [".\sprintf($tile, $name).']';
                $crawler = $this->client->request('POST', '/dashboards/mine/new/preview', ['definition' => $definition]);
                self::assertResponseStatusCodeSame(422);
                self::assertStringContainsString(\sprintf($error, $name), $crawler->text());
                $this->client->request('GET', '/dashboards/mine/new');
                $crawler = $this->client->submitForm('Save', ['dashboard[definition]' => $definition]);
                self::assertStringContainsString(\sprintf($error, $name), $crawler->text());
            }
        }
        $crawler = $this->client->request('POST', '/dashboards/mine/new/preview', ['definition' => "label: Mine\nroles: [ROLE_MAKER]\ntiles: [{ type: number, label: N, object: deal }]"]);
        self::assertStringContainsString('seen by you alone', $crawler->text());
        self::assertSame([], self::getContainer()->get(PersonalDashboardRepository::class)->ownedBy(self::MEMBER));

        $crawler = $this->client->request('POST', '/dashboards/mine/new/preview', ['definition' => self::DEALS]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('1', $crawler->text());
    }

    public function testATileOnWhatIsNoLongerReadableIsNotAvailable(): void
    {
        self::signIn($this->client, self::MEMBER, ['ROLE_MAKER']);
        $id = $this->create(self::DEALS);
        self::getContainer()->get(WorkspaceRolesInterface::class)->setPermissions('ROLE_MAKER', [Permissions::PERSONAL_DASHBOARDS]);

        $this->client->request('GET', '/d/'.$id.'/tiles/1');
        self::assertSelectorTextContains('turbo-frame', 'Not available to you.');
        // The page still opens to be changed.
        $this->client->request('GET', '/dashboards/mine/'.$id);
        self::assertResponseIsSuccessful();
    }

    public function testThereIsAMost(): void
    {
        self::signIn($this->client, self::MEMBER, ['ROLE_MAKER']);
        $this->client->request('GET', '/dashboards/mine/new');
        $repository = self::getContainer()->get(PersonalDashboardRepository::class);
        $now = new \DateTimeImmutable();
        for ($i = 0; $i < PersonalDashboards::MAX; ++$i) {
            $repository->add(self::MEMBER, Dashboard::personal(Uuid::v7()->toRfc4122(), self::DEALS, $now, $now));
        }
        $crawler = $this->client->submitForm('Save', ['dashboard[definition]' => self::DEALS]);
        self::assertStringContainsString('You have 20 dashboards of your own', $crawler->text());
        self::assertCount(PersonalDashboards::MAX, $repository->ownedBy(self::MEMBER));

        $this->client->request('GET', '/dashboards');
        self::assertSelectorNotExists('a[href="/dashboards/mine/new"]');
        $this->client->request('GET', '/dashboards/mine/new');
        self::assertResponseRedirects('/dashboards');
    }

    private function create(string $definition): string
    {
        $this->client->request('GET', '/dashboards/mine/new');
        $this->client->submitForm('Save', ['dashboard[definition]' => $definition]);
        self::assertResponseStatusCodeSame(303);

        return basename((string) $this->client->getResponse()->headers->get('Location'));
    }
}
