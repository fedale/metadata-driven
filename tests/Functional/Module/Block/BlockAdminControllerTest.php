<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Block;

use App\Module\Access\Contract\Permissions;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;

final class BlockAdminControllerTest extends WebTestCase
{
    use SignsIn;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testListsTheBlocksWithWhereEachIs(): void
    {
        self::signInAsSuperAdmin($this->client);
        $crawler = $this->client->request('GET', '/admin/blocks');

        self::assertResponseIsSuccessful();
        self::assertSame(
            [['Manage Built-in', 'manage', 'Sidebar'], ['Records Built-in', 'records', 'Sidebar'], ['Shortcuts Built-in', 'shortcuts', 'Header']],
            $crawler->filter('main tbody tr')->each(static fn (Crawler $row): array => $row->filter('td')->each(static fn (Crawler $cell): string => trim($cell->text()))),
        );
        self::assertSelectorTextSame('nav[data-block="manage"] .md-side-nav__item--current', 'Blocks');
    }

    public function testABlockGoesWhereverTheAdminPutsIt(): void
    {
        self::signInAsSuperAdmin($this->client);

        // The same block in every region: over and under the content, in the footer, in the header too.
        foreach (['header', 'content_top', 'content_bottom', 'footer'] as $region) {
            $this->place('records', $region);
            self::assertSelectorTextContains('.md-flash--success', 'Layout saved.');
        }
        $this->client->request('GET', '/notifications');
        self::assertSelectorExists('.md-topbar nav[data-block="records"] a[href="/forms"]');
        self::assertSelectorExists('.md-sidebar nav[data-block="records"]');
        self::assertSelectorExists('main > nav[data-block="records"]:not(:last-child)');
        self::assertSelectorExists('main > nav[data-block="records"]:last-child');
        self::assertSelectorExists('.md-footer nav[data-block="records"]');

        // One that folds, in a row: its groups are links to their first page.
        $this->place('manage', 'footer');
        $crawler = $this->client->request('GET', '/notifications');
        self::assertSame('/admin/objects/list', $crawler->filter('.md-footer nav[data-block="manage"] details a:contains("Objects")')->attr('href'));

        // Out of the sidebar, moved, and back to the standard.
        $this->change('remove', 'sidebar', 'records');
        $this->change('up', 'sidebar', 'manage');
        $this->client->request('GET', '/account');
        self::assertSelectorNotExists('.md-sidebar nav[data-block="records"]');
        self::assertSelectorExists('.md-sidebar > nav[data-block="manage"] + nav.md-account__nav');
        $this->client->request('GET', '/admin/blocks/layout');
        $this->client->submitForm('Return to the standard layout');
        $this->client->request('GET', '/account');
        self::assertSelectorExists('.md-sidebar > nav.md-account__nav + nav[data-block="records"] + nav[data-block="manage"]');
        self::assertSelectorNotExists('.md-footer nav');
    }

    public function testAnAreaHasALayoutOfItsOwn(): void
    {
        self::signInAsSuperAdmin($this->client);
        $crawler = $this->client->request('GET', '/admin/blocks/layout?area=records');
        self::assertCount(5, $crawler->filter('.md-block-region .md-badge'));

        $this->place('manage', 'footer', 'records');
        self::assertCount(4, $this->client->getCrawler()->filter('.md-block-region .md-badge'));
        $this->client->request('GET', '/');
        self::assertSelectorExists('.md-footer nav[data-block="manage"]');
        $this->client->request('GET', '/dashboards');
        self::assertSelectorNotExists('.md-footer nav[data-block="manage"]');

        $this->client->request('GET', '/admin/blocks/layout?area=records');
        $this->client->submitForm('Back to every page’s');
        $this->client->request('GET', '/');
        self::assertSelectorNotExists('.md-footer nav[data-block="manage"]');
    }

    public function testALayoutWithoutAWayBackSaysSoAndTheConsoleUndoesIt(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->change('remove', 'sidebar', 'manage');
        self::assertSelectorNotExists('.md-flash--warning');
        $this->change('remove', 'header', 'shortcuts');
        self::assertSelectorTextContains('.md-flash--warning', '/admin/blocks/layout');
        self::assertSelectorNotExists('.md-topbar__nav');
        // The page answers all the same, and the account menu is still there.
        self::assertSelectorExists('.md-topbar .md-user-menu');

        $kernel = self::$kernel ?? throw new \LogicException('No kernel.');
        $command = new CommandTester((new Application($kernel))->find('blocks:reset'));
        self::assertSame(0, $command->execute([]));
        $this->client->request('GET', '/');
        self::assertSelectorExists('nav[data-block="shortcuts"]');
        self::assertSelectorExists('nav[data-block="manage"]');
    }

    public function testNoLayoutGivesAccess(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->place('manage', 'content_top');

        self::signIn($this->client, 'anna@example.com');
        $this->client->request('GET', '/');
        self::assertSelectorNotExists('nav[data-block="manage"]');
        $this->client->request('GET', '/admin/blocks');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/blocks/layout', ['action' => 'reset', 'area' => 'every']);
        self::assertResponseStatusCodeSame(403);

        self::signIn($this->client, 'builder@example.com', [Permissions::ADMINISTER]);
        $this->client->request('GET', '/admin/blocks');
        self::assertResponseIsSuccessful();
    }

    public function testRefusesWhatDoesNotExist(): void
    {
        self::signInAsSuperAdmin($this->client);
        $token = (string) $this->client->request('GET', '/admin/blocks/layout')->filter('main input[name="_token"]')->first()->attr('value');
        $valid = ['_token' => $token, 'action' => 'place', 'area' => 'every', 'region' => 'footer', 'block' => 'records'];
        foreach (['area' => 'moon', 'region' => 'attic', 'block' => 'nothing', 'action' => 'burn'] as $key => $value) {
            $this->client->request('POST', '/admin/blocks/layout', [$key => $value] + $valid);
            self::assertResponseStatusCodeSame(404, $key);
        }
        $this->client->request('POST', '/admin/blocks/layout', ['_token' => 'wrong'] + $valid);
        $this->client->followRedirect();
        self::assertSelectorExists('.md-flash--error');
        self::assertSelectorNotExists('.md-footer nav');
    }

    private function place(string $block, string $region, string $area = 'every'): void
    {
        $crawler = $this->client->request('GET', '/admin/blocks/layout?area='.$area);
        $this->client->submit($crawler->filter(\sprintf('#region-%s .md-nav-add', $region))->form(['block' => $block]));
        $this->client->followRedirect();
    }

    private function change(string $action, string $region, string $block): void
    {
        $crawler = $this->client->request('GET', '/admin/blocks/layout');
        $form = $crawler->filter(\sprintf('#region-%s li[data-block-name="%s"] form', $region, $block))->reduce(static fn (Crawler $form): bool => $action === $form->filter('input[name="action"]')->attr('value'));
        $this->client->submit($form->form());
        $this->client->followRedirect();
    }
}
