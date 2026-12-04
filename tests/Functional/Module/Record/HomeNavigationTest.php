<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Record;

use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemKind;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\WorkspaceNavigationInterface;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The home page grouped by the workspace's sections (phase 2 of
 * docs/internal/app-package-plan.md), each link shown to whom may open it; then "Other".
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
    }

    public function testGroupsTheHomePageBySection(): void
    {
        self::signInAsSuperAdmin($this->client);

        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        // Reports lists nothing: left out. The product is in Shop through its grid view.
        self::assertSame([
            'Shop' => ['Categories', 'Products · Low stock'],
            'Other' => ['Suppliers'],
        ], self::sectionsOf($crawler));
        self::assertSame('/o/product/grid/low_stock', $crawler->filter('a:contains("Products · Low stock")')->attr('href'));
    }

    public function testShowsOnlyWhatTheUserMayOpen(): void
    {
        self::signIn($this->client, 'bruno@example.com', [Permissions::record('supplier', RecordAction::Read), Permissions::record('product', RecordAction::Read)]);

        $crawler = $this->client->request('GET', '/');

        self::assertSame(['Shop' => ['Products · Low stock'], 'Other' => ['Suppliers']], self::sectionsOf($crawler));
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
        self::assertSame(['Categories', 'Products', 'Suppliers'], self::sorted($crawler->filter('.md-link-list a')->each(static fn (Crawler $link): string => $link->text())));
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
            $groups[trim($heading->textContent)] = $list->filter('a')->each(static fn (Crawler $link): string => $link->text());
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
