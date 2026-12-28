<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared;

use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Tests\Support\CreatesPetObject;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The two page layouts (docs/architecture.md, "Page layout"): header, content and footer
 * (base.html.twig), and header, sidebar and content, footer (base_sidebar.html.twig), whose
 * sidebar holds the workspace's menu on every page, then what the page adds.
 */
final class PageLayoutTest extends WebTestCase
{
    use CreatesPetObject;
    use SignsIn;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::createPetObject(self::getContainer());
    }

    public function testAPageIsHeaderContentAndFooter(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/o/pet');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.md-layout.md-layout--sidebar > header.md-topbar + .md-layout__body > aside.md-sidebar + main.md-page#main');
        self::assertSelectorExists('body.md-layout > .md-layout__body + footer.md-footer');
        // The grid is in the content, which scrolls sideways when it is wider than the layout.
        self::assertSelectorExists('main.md-page [data-gridview]');
        self::assertSelectorTextContains('.md-footer__owner', '© '.date('Y'));
    }

    public function testEveryPageOfTheWorkspaceHasTheSameMenu(): void
    {
        $pet = self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('pet', ['name' => 'Rex']));
        self::signInAsSuperAdmin($this->client);

        // The page => the entry of the menu it is under, none for some.
        $menus = [];
        foreach ([
            '/' => 'Objects',
            '/forms' => 'Forms',
            '/views' => 'Views',
            '/dashboards' => 'Dashboards',
            '/o/pet' => 'Objects',
            '/o/pet/new' => 'Objects',
            '/o/pet/'.$pet->id.'/edit' => 'Objects',
            '/o/pet/'.$pet->id.'/history' => 'Objects',
            '/o/pet/import' => 'Objects',
            '/notifications' => null,
            '/account' => null,
            '/admin/objects/list' => null,
            '/admin/objects/new' => null,
            '/admin/objects/pet/fields' => null,
            '/admin/objects/pet/fields/new' => null,
            '/admin/objects/pet/views/new' => null,
        ] as $url => $current) {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            $menu = $crawler->filter('aside.md-sidebar > nav.md-side-nav')->first();
            $menus[$url] = $menu->filter('a')->each(static fn (Crawler $link): string => (string) $link->attr('href'));
            $marked = $crawler->filter('aside.md-sidebar > nav:first-child > a[aria-current]')->each(static fn (Crawler $link): string => trim($link->filter('.md-side-nav__label')->text()));
            self::assertSame(null === $current ? [] : [$current], $marked, $url);
            // Manage is open on the admin's pages, closed elsewhere.
            self::assertCount(str_starts_with($url, '/admin') ? 1 : 0, $menu->filter('details.md-side-nav__section[open]'), $url);
        }
        self::assertCount(1, array_unique($menus, \SORT_REGULAR));
    }

    public function testAMemberWithoutAdminPermissionsHasNoManage(): void
    {
        self::signIn($this->client, 'anna@example.com');
        $this->client->request('GET', '/');

        self::assertSelectorExists('.md-side-nav a[href="/forms"]');
        self::assertSelectorNotExists('.md-side-nav__section');
    }

    public function testAFrameOfARecordsPageLoadsWithoutTheSidebar(): void
    {
        $pet = self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('pet', ['name' => 'Rex']));
        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/o/pet/'.$pet->id.'/history', server: ['HTTP_TURBO_FRAME' => 'record-history-0']);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.md-sidebar');
        self::assertSelectorExists('turbo-frame#record-history-0');
    }

    public function testTheAccountPageHasItsMenuInTheSidebar(): void
    {
        self::signIn($this->client, 'anna@example.com');
        $this->client->request('GET', '/account');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.md-layout.md-layout--sidebar > .md-layout__body > aside.md-sidebar + main.md-page');
        // Under the workspace's menu, that of the account's pages, the current one marked.
        self::assertSelectorExists('aside.md-sidebar > nav.md-side-nav + nav.md-account__nav a[href="/account"][aria-current="page"]');
        self::assertSelectorExists('main.md-page section#profile');
        self::assertSelectorExists('body > footer.md-footer');
    }

    public function testTheSignInPageKeepsTheFooterWithoutTheHeader(): void
    {
        $this->client->request('GET', '/login');

        self::assertSelectorNotExists('.md-topbar');
        self::assertSelectorExists('body.md-layout > .md-layout__body > main.md-page > .md-login');
        self::assertSelectorExists('body.md-layout > footer.md-footer');
    }
}
