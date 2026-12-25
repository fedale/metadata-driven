<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Dashboard;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Dashboard\Application\DashboardAdministration;
use App\Module\Dashboard\Application\DashboardYaml;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Repository\DashboardShareRepository;
use App\Module\Dashboard\Domain\Repository\PersonalDashboardRepository;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * A dashboard copied among one's own, with what one may read of it; and one's own made the workspace's.
 *
 * ada reads the deals but not their cost, and not the salaries.
 */
final class DashboardCopyTest extends WebTestCase
{
    use SignsIn;

    private const string ADA = 'ada@example.com';

    private const string SALES = <<<'YAML'
        # Ask the director before changing it.
        label: Sales
        description: The year
        roles: [ROLE_MAKER]
        refresh: 5
        filters:
          - { name: stage, type: choice, label: Stage, fields: { deal: stage, salary: grade }, default: high }
          - { name: grade, type: choice, label: Grade, fields: { salary: grade } }
        tiles:
          - { type: number, label: Deals, object: deal, filters: [{ field: stage, value: won }] }
          - { type: number, label: Costs, object: deal, value: sum.cost }
          - { type: number, label: Dear, object: deal, filters: [{ field: cost, operator: gt, value: 9 }] }
          - { type: number, label: Wages, object: salary }
          - { type: records, label: Latest, object: deal, fields: [name, cost], width: 12 }
          - { type: records, label: Dearest, object: deal, fields: [name, cost], sort: -cost }
          - { type: records, label: Only costs, object: deal, fields: [cost] }
        YAML;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $container = self::getContainer();
        $metadata = $container->get(MetadataManagerInterface::class);
        $metadata->createObject('salary', 'Salary', 'Salaries');
        $metadata->createField('salary', 'grade', 'select', 'Grade', settings: ['options' => [['value' => 'high', 'label' => 'High']]]);
        $metadata->createObject('deal', 'Deal', 'Deals');
        $metadata->createField('deal', 'name', 'text', 'Name');
        $metadata->createField('deal', 'cost', 'number', 'Cost');
        $metadata->createField('deal', 'stage', 'select', 'Stage', settings: ['options' => [['value' => 'won', 'label' => 'Won']]]);
        $metadata->restrictField('deal', 'cost', FieldRestriction::Read);
        $container->get(PermissionSynchronizer::class)->syncAll();
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_MAKER', null, [Permissions::record('deal', RecordAction::Read), Permissions::PERSONAL_DASHBOARDS]);
        $container->get(DashboardAdministration::class)->create('sales', self::SALES);
    }

    public function testACopyHoldsOnlyWhatOneMayRead(): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->translate('it', 'dashboard.sales.label', 'Vendite');
        self::signIn($this->client, self::ADA, ['ROLE_MAKER']);
        $this->client->request('GET', '/d/sales');
        $crawler = $this->client->clickLink('Copy to mine');
        self::assertAnySelectorTextContains('[role="status"]', '5 tiles are missing, on data you may not read.');
        $source = $crawler->filter('[name="dashboard[definition]"]')->text(normalizeWhitespace: false);
        self::assertSame([
            'label' => 'Sales (copy)',
            'description' => 'The year',
            'refresh' => 5,
            'filters' => [['name' => 'stage', 'type' => 'choice', 'label' => 'Stage', 'fields' => ['deal' => 'stage']]],
            'tiles' => [
                ['type' => 'number', 'label' => 'Deals', 'object' => 'deal', 'filters' => [['field' => 'stage', 'value' => 'won']]],
                ['type' => 'records', 'label' => 'Latest', 'object' => 'deal', 'fields' => ['name'], 'width' => 12],
            ],
        ], DashboardYaml::parse($source));
        foreach (['cost', 'salary', 'grade', 'ROLE_MAKER', 'director'] as $hidden) {
            self::assertStringNotContainsString($hidden, $crawler->filter('main')->html(), $hidden);
        }

        // As it is, it can be saved; the one it comes from does not change.
        $this->client->submitForm('Save');
        self::assertResponseStatusCodeSame(303);
        self::assertCount(1, self::getContainer()->get(PersonalDashboardRepository::class)->ownedBy(self::ADA));
        self::assertSame(self::SALES, self::getContainer()->get(DashboardAdministration::class)->find('sales')?->source);

        $crawler = $this->client->request('GET', '/dashboards/mine/new?copy=sales', server: ['HTTP_ACCEPT_LANGUAGE' => 'it']);
        self::assertStringContainsString('Vendite (copia)', $crawler->filter('[name="dashboard[definition]"]')->text());
    }

    public function testOnlyADashboardOneSeesIsCopied(): void
    {
        self::getContainer()->get(DashboardAdministration::class)->create('board', "label: Board\nroles: [ROLE_SUPER_ADMIN]\ntiles: [{ type: number, label: N, object: deal }]");
        self::createUser('bob@example.com');
        $id = $this->personal('bob@example.com', "label: Bob's\ntiles: [{ type: number, label: N, object: deal }]");
        self::getContainer()->get(\Fedale\RbacBundle\Contract\RbacManagerInterface::class)->assign('bob@example.com', 'ROLE_MAKER');
        self::signIn($this->client, self::ADA, ['ROLE_MAKER']);
        foreach (['board', 'nothing', $id, 'No:Name'] as $name) {
            $this->client->request('GET', '/dashboards/mine/new?copy='.$name);
            self::assertResponseStatusCodeSame(404, $name);
        }

        // Shared, it is.
        self::getContainer()->get(DashboardShareRepository::class)->shareWithMember($id, self::ADA);
        $this->client->request('GET', '/d/'.$id);
        $crawler = $this->client->clickLink('Copy to mine');
        self::assertStringContainsString("Bob's (copy)", $crawler->filter('[name="dashboard[definition]"]')->text());

        // Not offered to who may have none of their own.
        self::signIn($this->client, 'carl@example.com');
        self::getContainer()->get(DashboardShareRepository::class)->shareWithMember($id, 'carl@example.com');
        $this->client->request('GET', '/d/'.$id);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.md-page__actions');
        $this->client->request('GET', '/dashboards/mine/new?copy='.$id);
        self::assertResponseStatusCodeSame(403);
    }

    public function testOnesOwnIsMadeTheWorkspaces(): void
    {
        self::signIn($this->client, self::ADA, ['ROLE_MAKER']);
        $source = "# Mine\nlabel: 2026 – Più vendite!\ntiles: [{ type: number, label: N, object: deal }]";
        $adas = $this->personal(self::ADA, $source);
        $this->client->request('GET', '/d/'.$adas);
        self::assertSelectorTextNotContains('.md-page__actions', 'workspace');
        $this->client->request('GET', '/admin/dashboards/new?personal='.$adas);
        self::assertResponseStatusCodeSame(403);

        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/admin/dashboards/new?personal='.$adas);
        self::assertResponseStatusCodeSame(404);
        $id = $this->personal('admin@example.com', $source);
        $this->client->request('GET', '/d/'.$id);
        $crawler = $this->client->clickLink("Make it the workspace's");
        self::assertSame('piu_vendite', $crawler->filter('[name="dashboard[name]"]')->attr('value'));
        self::assertSame($source, $crawler->filter('[name="dashboard[definition]"]')->text(normalizeWhitespace: false));
        self::assertAnySelectorTextContains('[role="status"]', 'which stays yours');

        $this->client->submitForm('Save', ['dashboard[definition]' => $source."\nroles: [ROLE_MAKER]"]);
        self::assertResponseRedirects('/admin/dashboards/piu_vendite', 303);
        self::assertSame($source, self::getContainer()->get(PersonalDashboardRepository::class)->find('admin@example.com', $id)?->source);
        self::signIn($this->client, 'bob@example.com', ['ROLE_MAKER']);
        $this->client->request('GET', '/d/piu_vendite');
        self::assertResponseIsSuccessful();
    }

    private function personal(string $email, string $source): string
    {
        $id = Uuid::v7()->toRfc4122();
        $now = new \DateTimeImmutable();
        self::getContainer()->get(PersonalDashboardRepository::class)->add($email, Dashboard::personal($id, $source, $now, $now));

        return $id;
    }
}
