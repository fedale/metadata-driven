<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared;

use App\Tests\Support\CreatesPetObject;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The two page layouts (docs/architecture.md, "Page layout"): header, content and footer
 * (base.html.twig), and header, sidebar and content, footer (base_sidebar.html.twig).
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
        self::assertSelectorExists('body.md-layout:not(.md-layout--sidebar) > header.md-topbar + .md-layout__body > main.md-page#main');
        self::assertSelectorExists('body.md-layout > .md-layout__body + footer.md-footer');
        self::assertSelectorNotExists('.md-sidebar');
        // The grid is in the content, which scrolls sideways when it is wider than the layout.
        self::assertSelectorExists('main.md-page [data-gridview]');
        self::assertSelectorTextContains('.md-footer__owner', '© '.date('Y'));
    }

    public function testTheTopBarHasTheButtonOfItsCompactMenu(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        // Before what it unfolds (app.css reaches it from the button's state), folded at first.
        self::assertSelectorExists('.md-topbar[data-controller="topbar-menu"] > button.md-topbar__toggle[aria-expanded="false"][aria-controls="md-topbar-nav"] ~ nav#md-topbar-nav a[href="/"]');
        self::assertSelectorExists('.md-topbar__toggle ~ .md-topbar__user .md-user-menu');
    }

    public function testTheAccountPageHasItsMenuInTheSidebar(): void
    {
        self::signIn($this->client, 'anna@example.com');
        $this->client->request('GET', '/account');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.md-layout.md-layout--sidebar > .md-layout__body > aside.md-sidebar + main.md-page');
        // The menu of the account's pages, the current one marked, is the sidebar; the page is the content.
        self::assertSelectorExists('aside.md-sidebar > nav.md-account__nav a[href="/account"][aria-current="page"]');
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
