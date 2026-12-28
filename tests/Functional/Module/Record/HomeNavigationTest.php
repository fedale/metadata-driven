<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Record;

use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemKind;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\WorkspaceNavigationInterface;
use App\Module\Preference\Application\Branding\WorkspaceBranding;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The Records pages grouped by the workspace's sections (phase 2 of
 * docs/internal/app-package-plan.md), each link shown to whom may open it; then "Other". The
 * objects at /, the forms at /forms, the grid views at /views, the sidebar linking them.
 */
final class HomeNavigationTest extends WebTestCase
{
    use SignsIn;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $manager = self::getContainer()->get(MetadataManagerInterface::class);
        $manager->createObject('product', 'Product', 'Products');
        $category = $manager->createObject('category', 'Category', 'Categories');
        $junction = $manager->createObject('product_tag', 'Product tag', 'Product tags');
        $manager->createObject('supplier', 'Supplier', 'Suppliers');
        $manager->createField('product', 'sku', 'text', 'SKU');
        $stock = $manager->saveView('product', ViewKind::Grid, 'low_stock', "columns: [sku]\n");

        $navigation = self::getContainer()->get(WorkspaceNavigationInterface::class);
        $navigation->createSection('reports', 'Reports');
        $shop = $navigation->createSection('shop', 'Shop');
        $navigation->moveSection($shop, 0);
        $navigation->addItem($shop, NavigationItemKind::Object, $category);
        $navigation->addItem($shop, NavigationItemKind::View, $stock);
        $navigation->hideObject($junction, true);

        $order = $manager->saveForm('order', "label: Order\nobject: product\nfields: [sku]\n");
        $manager->createField('supplier', 'name', 'text', 'Name');
        $manager->saveForm('supply', "label: Supply\nobject: supplier\nfields: [name]\n");
        $navigation->addItem($shop, NavigationItemKind::Form, $order);
    }

    public function testGroupsTheHomePageBySection(): void
    {
        self::signInAsSuperAdmin($this->client);

        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        // Reports lists nothing: left out. The product is in no section: its grid view is.
        self::assertSame(['Shop' => ['Categories'], 'Other' => ['Products', 'Suppliers']], self::sectionsOf($crawler));
        self::assertSame('/admin/objects/new', $crawler->filter('.md-page__actions a:contains("Add object")')->attr('href'));
    }

    public function testShowsHowManyRecordsEachObjectHolds(): void
    {
        $records = self::getContainer()->get(RecordManagerInterface::class);
        $records->create(new RecordInput('supplier', ['name' => 'Acme']));
        $gone = $records->create(new RecordInput('supplier', ['name' => 'Gone']));
        $records->create(new RecordInput('supplier', ['name' => 'Globex']));
        $records->delete('supplier', $gone->id);
        self::signInAsSuperAdmin($this->client);

        $crawler = $this->client->request('GET', '/');

        // The deleted one left out.
        $count = static fn (string $label): string => $crawler->filter(\sprintf('.md-tile:contains("%s") .md-tile__count', $label))->each(static fn (Crawler $badge): string => (string) $badge->attr('title'))[0] ?? '';
        self::assertSame('2 records', $count('Suppliers'));
        self::assertSame('No records', $count('Categories'));
    }

    public function testListsTheFormsOnAPageOfTheirOwn(): void
    {
        self::signInAsSuperAdmin($this->client);

        $crawler = $this->client->request('GET', '/forms');

        self::assertResponseIsSuccessful();
        self::assertSame(['Shop' => ['Order'], 'Other' => ['Supply']], self::sectionsOf($crawler));
        self::assertSame('/f/order/new', $crawler->filter('a:contains("Order")')->attr('href'));
        self::assertSame('/admin/forms/new', $crawler->filter('.md-page__actions a:contains("Add form")')->attr('href'));
        // The sidebar: its pages, this one current, each with how many links it holds.
        self::assertSame(
            [['/', 'Objects 3', null], ['/forms', 'Forms 2', 'page'], ['/views', 'Views 1', null], ['/dashboards', 'Dashboards 0', null]],
            $crawler->filter('.md-side-nav > a')->each(static fn (Crawler $link): array => [$link->attr('href'), preg_replace('/\s+/', ' ', trim($link->text())), $link->attr('aria-current')]),
        );
    }

    public function testListsTheGridViewsOnAPageOfTheirOwn(): void
    {
        $manager = self::getContainer()->get(MetadataManagerInterface::class);
        $manager->saveView('supplier', ViewKind::Grid, 'main', "columns: [name]\n");
        // Neither a form view, nor one of a hidden object.
        $manager->saveView('supplier', ViewKind::Form, 'sheet', '<div>{name}</div>');
        $manager->createField('product_tag', 'name', 'text', 'Name');
        $manager->saveView('product_tag', ViewKind::Grid, 'main', "columns: [name]\n");
        self::signInAsSuperAdmin($this->client);

        $crawler = $this->client->request('GET', '/views');

        self::assertResponseIsSuccessful();
        self::assertSame(['Shop' => ['Products · Low stock'], 'Other' => ['Suppliers · Main']], self::sectionsOf($crawler));
        self::assertSame('/o/product/grid/low_stock', $crawler->filter('a:contains("Products · Low stock")')->attr('href'));
        self::assertCount(0, $crawler->filter('.md-tile__count'));
        self::assertSelectorNotExists('.md-page__actions');
        self::assertSame('page', $crawler->filter('.md-side-nav a[href="/views"]')->attr('aria-current'));
        $this->client->request('GET', '/o/supplier/grid/main');
        self::assertResponseIsSuccessful();
    }

    public function testTheDashboardsPageHasTheSameSidebar(): void
    {
        self::signInAsSuperAdmin($this->client);
        $entries = fn (string $url): array => $this->client->request('GET', $url)->filter('.md-side-nav > a')->each(static fn (Crawler $link): string => preg_replace('/\s+/', ' ', trim($link->text())) ?? '');

        self::assertSame(['Objects 3', 'Forms 2', 'Views 1', 'Dashboards 0'], $entries('/dashboards'));
        self::assertSame($entries('/forms'), $entries('/dashboards'));
    }

    public function testShowsASearchBoxPastTheWorkspacesThreshold(): void
    {
        self::signInAsSuperAdmin($this->client);
        // 3 objects, 2 forms: under the default 20, no search box.
        $this->client->request('GET', '/');
        self::assertSelectorNotExists('input[type=search]');

        self::getContainer()->get(WorkspaceBranding::class)->changeSearchThreshold(2);
        $crawler = $this->client->request('GET', '/');
        self::assertSelectorExists('input[type=search][data-tile-filter-target=input][placeholder="Search the objects"]');
        // The lens on the right; the button emptying the box, until one types.
        self::assertSelectorExists('.md-home__search-icon[data-tile-filter-target=lens]');
        self::assertSelectorExists('button.md-home__search-reset[hidden][aria-label="Clear the search"]');
        // Each tile carries its label for the filter.
        self::assertSame(['Categories', 'Products', 'Suppliers'], $crawler->filter('[data-tile-filter-target=tile]')->each(static fn (Crawler $tile): string => (string) $tile->attr('data-label')));
        // 2 forms: not more than 2.
        $this->client->request('GET', '/forms');
        self::assertSelectorNotExists('input[type=search]');
    }

    public function testShowsOnlyWhatTheUserMayOpen(): void
    {
        self::signIn($this->client, 'bruno@example.com', [Permissions::record('supplier', RecordAction::Read), Permissions::record('product', RecordAction::Read)]);

        $crawler = $this->client->request('GET', '/');

        self::assertSame(['Products', 'Suppliers'], $crawler->filter('.md-tile__label')->each(static fn (Crawler $link): string => $link->text()));
        self::assertSame(['Shop' => ['Products · Low stock']], self::sectionsOf($this->client->request('GET', '/views')));
        // Without admin.metadata: no button to add an object, nor a form.
        self::assertSelectorNotExists('.md-page__actions');
        $this->client->request('GET', '/forms');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.md-page__actions');
        self::assertSelectorTextContains('main', 'There is no form you can fill in yet.');
    }

    public function testWithoutSectionsTheHomePageIsAsBefore(): void
    {
        $navigation = self::getContainer()->get(WorkspaceNavigationInterface::class);
        foreach ($navigation->sections() as $section) {
            $navigation->deleteSection($section->id);
        }
        self::signInAsSuperAdmin($this->client);

        $crawler = $this->client->request('GET', '/');

        self::assertCount(0, $crawler->filter('main h2'));
        self::assertSame(['Categories', 'Products', 'Suppliers'], self::sorted($crawler->filter('.md-tile__label')->each(static fn (Crawler $link): string => $link->text())));
    }

    /**
     * Each heading with its links; the links before any heading under "Other".
     *
     * @return array<string, list<string>>
     */
    private static function sectionsOf(Crawler $crawler): array
    {
        $groups = [];
        foreach ($crawler->filter('h2') as $heading) {
            $list = (new Crawler($heading))->nextAll()->filter('ul')->first();
            $groups[trim($heading->textContent)] = $list->filter('.md-tile__label')->each(static fn (Crawler $link): string => $link->text());
        }

        return $groups;
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private static function sorted(array $values): array
    {
        sort($values);

        return $values;
    }
}
