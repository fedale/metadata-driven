<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared;

use App\Module\Access\Contract\Permissions;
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
 * sidebar holds what the page adds, then the workspace's blocks, the same on every page.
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
        self::assertSelectorTextSame('.md-topbar__brand', 'Telaium');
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
            $menu = $crawler->filter('aside.md-sidebar > nav[data-block]');
            $menus[$url] = $menu->filter('a')->each(static fn (Crawler $link): string => (string) $link->attr('href'));
            $marked = $crawler->filter('nav[data-block="records"] > a[aria-current]')->each(static fn (Crawler $link): string => trim($link->filter('.md-side-nav__label')->text()));
            self::assertSame(null === $current ? [] : [$current], $marked, $url);
            // Manage is open on the admin's pages, closed elsewhere.
            self::assertCount(str_starts_with($url, '/admin') ? 1 : 0, $menu->filter('details.md-side-nav__section[open]'), $url);
        }
        self::assertCount(1, array_unique($menus, \SORT_REGULAR));
    }

    public function testWhatAPageAddsComesFirst(): void
    {
        self::signInAsSuperAdmin($this->client);

        $crawler = $this->client->request('GET', '/admin/objects/pet/fields');
        self::assertSame(['Sections of the object', 'Records', 'Manage'], $crawler->filter('aside.md-sidebar > nav')->each(static fn (Crawler $nav): string => (string) $nav->attr('aria-label')));
    }

    public function testManageShowsEachSectionToWhoeverHoldsItsPermission(): void
    {
        $shown = [];
        foreach ([
            Permissions::ADMINISTER => ['Objects', 'Forms', 'Views', 'Dashboards', 'Translations', 'Navigation', 'Blocks', 'Packages'],
            Permissions::MEMBERS => ['Members'],
            Permissions::ROLES => ['Roles & Permissions'],
            Permissions::WORKFLOWS => ['Workflows'],
            Permissions::HISTORY => ['History'],
            Permissions::API => ['API'],
            Permissions::SETTINGS => ['Settings'],
        ] as $permission => $sections) {
            self::signIn($this->client, str_replace('.', '-', $permission).'@example.com', [$permission]);
            $crawler = $this->client->request('GET', '/');
            $shown[$permission] = $crawler->filter('nav[data-block="manage"] .md-side-nav__section-body > a, nav[data-block="manage"] .md-side-nav__section-body > details > summary')->each(static fn (Crawler $entry): string => trim($entry->text()));
            self::assertSame($sections, $shown[$permission], $permission);
        }
    }

    public function testAMemberWithoutAdminPermissionsHasNoManage(): void
    {
        self::signIn($this->client, 'anna@example.com');
        $this->client->request('GET', '/');

        self::assertSelectorExists('.md-side-nav a[href="/forms"]');
        self::assertSelectorNotExists('nav[data-block="manage"]');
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

    public function testTheTopBarHasTheButtonOfItsCompactMenu(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        // Before what it unfolds (app.css reaches it from the button's state), folded at first.
        self::assertSelectorExists('.md-topbar[data-controller="topbar-menu"] > button.md-topbar__toggle[aria-expanded="false"][aria-controls="md-topbar-links"] ~ #md-topbar-links > nav.md-topbar__nav a[href="/"]');
        self::assertSelectorExists('.md-topbar__toggle ~ .md-topbar__user .md-user-menu');
    }

    public function testTheAccountPageHasItsMenuInTheSidebar(): void
    {
        self::signIn($this->client, 'anna@example.com');
        $this->client->request('GET', '/account');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.md-layout.md-layout--sidebar > .md-layout__body > aside.md-sidebar + main.md-page');
        // Over the blocks, the menu of the account's pages, the current one marked.
        self::assertSelectorExists('aside.md-sidebar > nav.md-account__nav a[href="/account"][aria-current="page"]');
        self::assertSelectorExists('aside.md-sidebar > nav.md-account__nav + nav[data-block="records"]');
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
