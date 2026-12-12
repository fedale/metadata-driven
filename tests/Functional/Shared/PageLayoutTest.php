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

    public function testTheAccountPageHasItsMenuInTheSidebar(): void
    {
        self::signIn($this->client, 'anna@example.com');
        $this->client->request('GET', '/account');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.md-layout.md-layout--sidebar > .md-layout__body > aside.md-sidebar + main.md-page');
        // The menu of the sections, marked as the page scrolls, is the sidebar; the sections are the content.
        self::assertSelectorExists('aside.md-sidebar > nav.md-account__nav[data-controller="scroll-spy"] a[href="#profile"][data-scroll-spy-target="link"]');
        self::assertSelectorExists('main.md-page .md-account__sections > section#profile');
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
