<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Block;

use App\Module\Access\Contract\AccessSetupInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Block\Application\BlockAdministration;
use App\Module\Block\Application\Layouts;
use App\Module\Block\Domain\Model\Area;
use App\Module\Block\Domain\Model\Block;
use App\Module\Block\Domain\Model\Region;
use App\Module\Dashboard\Application\DashboardAdministration;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataTranslationsInterface;
use App\Tests\Support\SignsIn;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The blocks a workspace makes for itself: written in the admin, placed by the layout, seen by each
 * reader with only what they may open.
 */
final class WorkspaceBlocksTest extends WebTestCase
{
    use SignsIn;

    private const string EVERYTHING = <<<'YAML'
        type: menu
        label: Sales
        items:
          - { object: deal }
          - { view: deal.won, label: Won deals }
          - { form: order }
          - { dashboard: numbers }
          - { page: members }
          - { url: 'https://example.com/help', label: Help }
          - { page: records, label: For the boss, visible_to: [ROLE_BOSS] }
        YAML;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('deal', 'Deal', 'Deals');
        $metadata->createField('deal', 'name', 'text', 'Name');
        $metadata->saveView('deal', ViewKind::Grid, 'won', "columns:\n  - name\n");
        $metadata->saveForm('order', "object: deal\nlabel: New order\nfields: [name]\n");
        $roles = self::getContainer()->get(WorkspaceRolesInterface::class);
        $roles->createRole('ROLE_BOSS', null, []);
        $roles->createRole('ROLE_TEAM', null, []);
        self::getContainer()->get(DashboardAdministration::class)->create('numbers', "label: Numbers\nroles: [ROLE_TEAM]\ntiles:\n  - { type: number, label: Deals, object: deal }\n");
    }

    public function testTheAdminMakesABlockThenPlacesIt(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/admin/blocks');
        $this->client->clickLink('New menu');
        self::assertSelectorExists('code:contains("object: deal")');
        $this->client->submitForm('Save', ['block[name]' => 'block_1', 'block[definition]' => self::EVERYTHING]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'It is on no page yet');
        self::assertSelectorTextContains('.md-form-editor__meta', 'Nowhere');
        self::assertSelectorNotExists('nav[data-block="block_1"]');

        // Placed as any other, in two regions.
        foreach (['sidebar', 'footer'] as $region) {
            $crawler = $this->client->request('GET', '/admin/blocks/layout');
            $select = $crawler->filter(\sprintf('#region-%s .md-nav-add', $region));
            $this->client->submit($select->form(['block' => (string) $select->filter('option:contains("Sales")')->attr('value')]));
        }
        $this->client->request('GET', '/o/deal');
        self::assertSelectorTextSame('.md-sidebar nav[data-block="block_1"] .md-side-nav__title', 'Sales');
        self::assertSelectorTextSame('.md-sidebar nav[data-block="block_1"] [aria-current="page"]', 'Deals');
        self::assertSelectorExists('.md-footer nav[data-block="block_1"] a[href="https://example.com/help"][rel="noopener"]');
        self::assertSame(['Deals', 'Won deals', 'New order', 'Numbers', 'Members', 'Help', 'For the boss'], $this->links());

        $crawler = $this->client->request('GET', '/admin/blocks');
        self::assertSame(['Sales', 'block_1', 'Sidebar, Footer'], $crawler->filter('main tbody tr:contains("block_1") td')->each(static fn (Crawler $cell): string => trim($cell->text())));

        // Deleted, it leaves the layout too.
        $this->client->clickLink('Sales');
        $this->client->submitForm('Delete the block');
        $this->client->followRedirect();
        self::assertSelectorNotExists('nav[data-block="block_1"]');
        self::assertSame(['page', 'records', 'manage'], self::getContainer()->get(Layouts::class)->of(Region::Sidebar, Area::Every));
    }

    public function testAnItemShowsOnlyToWhoeverMayOpenIt(): void
    {
        $this->placed('block_1', self::EVERYTHING);

        // A right on each thing, one at a time; "visible_to" is on the last item alone.
        foreach ([
            'nobody@example.com' => [[], ['Help']],
            'reader@example.com' => [[Permissions::record('deal', RecordAction::Read)], ['Deals', 'Won deals', 'Help']],
            'writer@example.com' => [[Permissions::record('deal', RecordAction::Create)], ['New order', 'Help']],
            'team@example.com' => [['ROLE_TEAM'], ['Numbers', 'Help']],
            'people@example.com' => [[Permissions::MEMBERS], ['Members', 'Help']],
            'boss@example.com' => [['ROLE_BOSS'], ['Help', 'For the boss']],
        ] as $email => [$items, $links]) {
            self::signIn($this->client, $email, $items);
            $this->client->request('GET', '/account');
            self::assertSame($links, $this->links(), $email);
        }
    }

    public function testThePreviewIsWhatAMemberOfTheRoleSees(): void
    {
        self::getContainer()->get(AccessSetupInterface::class)->syncAll();
        $roles = self::getContainer()->get(WorkspaceRolesInterface::class);
        $roles->setPermissions('ROLE_TEAM', [Permissions::record('deal', RecordAction::Read)]);
        $roles->setPermissions('ROLE_BOSS', [Permissions::MEMBERS]);
        // Through the roles it contains, too.
        $roles->createRole('ROLE_CHIEF', null, []);
        $roles->setChildRoles('ROLE_CHIEF', ['ROLE_BOSS', 'ROLE_TEAM']);
        $this->placed('block_1', self::EVERYTHING);

        $seen = [
            'ROLE_TEAM' => ['Deals', 'Won deals', 'Numbers', 'Help'],
            'ROLE_BOSS' => ['Members', 'Help', 'For the boss'],
            'ROLE_CHIEF' => ['Deals', 'Won deals', 'Numbers', 'Members', 'Help', 'For the boss'],
        ];
        foreach ($seen as $role => $links) {
            self::signIn($this->client, strtolower($role).'@example.com', [$role]);
            $this->client->request('GET', '/account');
            self::assertSame($links, $this->links(), $role);
        }
        self::signInAsSuperAdmin($this->client);
        foreach ($seen as $role => $links) {
            self::assertSame($links, $this->previewed(self::EVERYTHING, $role), $role);
        }
        self::assertSelectorTextContains('.gv-muted', '6 of 7 items');
        // The admin is themselves again, in the same request and in the next.
        self::assertCount(7, $this->previewed(self::EVERYTHING));
        self::assertSelectorNotExists('.gv-muted');

        self::assertSame([], $this->previewed("type: text\nlabel: Hi\nvisible_to: [ROLE_BOSS]\ntext: Hello\n", 'ROLE_TEAM'));
        self::assertSelectorTextContains('.gv-muted', 'Not shown');
        // Folded on the pages, open here.
        $this->previewed("type: menu\nlabel: Hi\nfolds: true\nitems: [{ page: records }]\n");
        self::assertSelectorExists('details[open]');
    }

    public function testOnlyAnAdminPreviewsAndOnlyAsARoleOfTheWorkspace(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->client->request('POST', '/admin/blocks/preview', ['definition' => "type: menu\nlabel: A\nitems: [{ object: moon }]\n", 'role' => 'ROLE_BOSS']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.md-visual__problems', 'there is no "moon"');
        // A permission is no role, nor is one that isn't there.
        foreach (['ROLE_NOBODY', Permissions::MEMBERS] as $role) {
            $this->client->request('POST', '/admin/blocks/preview', ['definition' => self::EVERYTHING, 'role' => $role]);
            self::assertResponseStatusCodeSame(404);
        }
        self::signIn($this->client, 'boss@example.com', ['ROLE_BOSS']);
        $this->client->request('POST', '/admin/blocks/preview', ['definition' => self::EVERYTHING, 'role' => 'ROLE_BOSS']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testTheVisualEditorOffersWhatABlockMayName(): void
    {
        self::signInAsSuperAdmin($this->client);
        $crawler = $this->client->request('GET', '/admin/blocks/new');
        $catalogue = json_decode((string) $crawler->filter('[data-block-editor-catalogue-value]')->attr('data-block-editor-catalogue-value'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($catalogue);
        ['targets' => $targets, 'roles' => $roles, 'permissions' => $permissions] = $catalogue;
        self::assertIsArray($targets);
        self::assertIsArray($roles);
        self::assertIsArray($permissions);
        self::assertSame(['deal' => 'Deals'], $targets['object']);
        self::assertSame(['numbers' => 'Numbers'], $targets['dashboard']);
        self::assertArrayHasKey('ROLE_BOSS', $roles);
        self::assertArrayHasKey(Permissions::MEMBERS, $permissions);
        self::assertSelectorExists('#block-preview-role option[value="ROLE_BOSS"]');
        self::assertSelectorNotExists('#block-preview-role[name]');
        // Each text the editor may ask for is there, translated.
        $texts = (string) $crawler->filter('[data-block-editor-texts-value]')->attr('data-block-editor-texts-value');
        self::assertStringNotContainsString('admin.', $texts);
    }

    public function testVisibleToHidesButGivesNothing(): void
    {
        $this->placed('block_1', "type: menu\nlabel: Deals\nvisible_to: [ROLE_BOSS, ROLE_TEAM]\nitems:\n  - { object: deal }\n");

        // Of the role, but without the right on the records: nothing is left, nor is the block.
        self::signIn($this->client, 'boss@example.com', ['ROLE_BOSS']);
        $this->client->request('GET', '/account');
        self::assertSelectorNotExists('nav[data-block="block_1"]');
        $this->client->request('GET', '/o/deal');
        self::assertResponseStatusCodeSame(403);

        // With the right, but none of the roles.
        self::signIn($this->client, 'reader@example.com', [Permissions::record('deal', RecordAction::Read)]);
        $this->client->request('GET', '/account');
        self::assertSelectorNotExists('nav[data-block="block_1"]');

        self::signIn($this->client, 'both@example.com', ['ROLE_TEAM', Permissions::record('deal', RecordAction::Read)]);
        $this->client->request('GET', '/account');
        self::assertSame(['Deals'], $this->links());
    }

    public function testATextGoesInAnyRegionAndRunsNoScript(): void
    {
        $id = $this->placed('welcome', "type: text\nlabel: Welcome\ntext: |\n  **Hello** <script>alert(1)</script>\n")->id;
        $layouts = self::getContainer()->get(Layouts::class);
        foreach (Region::cases() as $region) {
            $layouts->place($region, Area::Every, $id);
        }
        self::signIn($this->client, 'anna@example.com');
        $crawler = $this->client->request('GET', '/account');

        self::assertCount(5, $crawler->filter('[data-block="welcome"] strong'));
        self::assertCount(0, $crawler->filter('[data-block="welcome"] script'));
        self::assertSelectorTextContains('[data-block="welcome"]', '<script>alert(1)</script>');
    }

    public function testRefusesWhatItCanNotShow(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/admin/blocks/new');
        $this->client->submitForm('Save', ['block[name]' => 'bad', 'block[definition]' => "type: menu\nlabel: A\nvisible_to: [ROLE_NOBODY]\nitems:\n  - { object: moon }\n  - { view: deal.lost }\n  - { page: admin_index }\n"]);
        self::assertResponseStatusCodeSame(422);
        foreach (['visible_to: there is no role or permission "ROLE_NOBODY"', 'items.1.object: there is no "moon"', 'items.2.view: there is no "deal.lost"', 'items.3.page: there is no "admin_index"'] as $problem) {
            self::assertSelectorTextContains('.md-form-editor__form', $problem);
        }
        foreach (['records', 'layout', 'new', 'preview', 'page', 'Bad name'] as $name) {
            $this->client->request('GET', '/admin/blocks/new?type=text');
            $this->client->submitForm('Save', ['block[name]' => $name]);
            self::assertResponseStatusCodeSame(422, $name);
        }
        $this->client->request('GET', '/admin/blocks/new?type=html');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/admin/blocks/nothing');
        self::assertResponseStatusCodeSame(404);

        self::signIn($this->client, 'anna@example.com');
        foreach (['/admin/blocks/new', '/admin/blocks/nothing'] as $address) {
            $this->client->request('GET', $address);
            self::assertResponseStatusCodeSame(403);
        }
        $this->client->request('POST', '/admin/blocks/nothing/delete');
        self::assertResponseStatusCodeSame(403);
    }

    public function testABlockThatCanNotBeReadBreaksNoPage(): void
    {
        $this->placed('block_1', self::EVERYTHING);
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE core.block SET source = ?', ["type: hologram\n"]);
        self::signInAsSuperAdmin($this->client);

        $this->client->request('GET', '/account');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('nav[data-block="block_1"]');
        $this->client->request('GET', '/admin/blocks/block_1');
        self::assertResponseIsSuccessful();
    }

    public function testFollowsTheNamesOfWhatItOpens(): void
    {
        $read = Permissions::record('deal', RecordAction::Read);
        $this->placed('block_1', "type: menu\nlabel: Sales\nvisible_to: [ROLE_BOSS, {$read}]\nitems:\n  - { object: deal, label: My deals }\n  - { view: deal.won }\n  - { form: order }\n");
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->translate('it', 'block.block_1.item.object.deal', 'Le mie trattative');
        $metadata->translate('it', 'block.block_1.label', 'Vendite');

        $metadata->renameObject('deal', 'opportunity');
        self::getContainer()->get(WorkspaceRolesInterface::class)->renameRole('ROLE_BOSS', 'ROLE_CHIEF');
        $source = $this->block('block_1')->source;
        self::assertStringContainsString('object: opportunity', $source);
        self::assertStringContainsString('view: opportunity.won', $source);
        self::assertStringContainsString("  - ROLE_CHIEF\n  - record.opportunity.read\n", $source);
        self::assertSame(['block.block_1.item.object.opportunity' => 'Le mie trattative', 'block.block_1.label' => 'Vendite'], $this->italian());

        // In the reader's language: its own labels, then its targets'.
        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/account', server: ['HTTP_ACCEPT_LANGUAGE' => 'it']);
        self::assertSelectorTextSame('.md-sidebar nav[data-block="block_1"] .md-side-nav__title', 'Vendite');
        self::assertSame('Le mie trattative', $this->links()[0]);
        $this->client->request('GET', '/admin/translations/it');
        self::assertSelectorExists('.md-translations a[href="/admin/blocks/block_1"]');

        // A form deleted takes its item away; an object the block opens can't be archived.
        $metadata->deleteForm('order');
        $this->client->request('GET', '/account');
        self::assertCount(2, $this->links());
        $this->expectExceptionMessageMatches('/block "block_1" \(object opportunity, view opportunity\.won\)/');
        $metadata->archiveObject('opportunity');
    }

    public function testTheTranslationsGoWithTheirTexts(): void
    {
        $block = $this->placed('block_1', "type: menu\nlabel: Sales\nitems:\n  - { object: deal, label: Mine }\n  - { page: records, label: All }\n");
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        foreach (['label' => 'Vendite', 'item.object.deal' => 'Mie', 'item.page.records' => 'Tutto'] as $key => $text) {
            $metadata->translate('it', 'block.block_1.'.$key, $text);
        }
        $administration = self::getContainer()->get(BlockAdministration::class);
        $administration->update($block, "type: menu\nlabel: Sales\nitems:\n  - { object: deal, label: Ours }\n  - { page: records }\n");
        self::assertSame(['block.block_1.item.object.deal' => 'Mie', 'block.block_1.label' => 'Vendite'], $this->italian());

        $administration->delete($this->block('block_1'));
        self::assertSame([], $this->italian());
    }

    private function placed(string $name, string $source): Block
    {
        $block = self::getContainer()->get(BlockAdministration::class)->create($name, $source);
        self::getContainer()->get(Layouts::class)->place(Region::Sidebar, Area::Every, $block->id);

        return $block;
    }

    private function block(string $name): Block
    {
        return self::getContainer()->get(BlockAdministration::class)->find($name) ?? throw new \LogicException('No block.');
    }

    /**
     * @return list<string> the items of block_1 in the sidebar
     */
    private function links(): array
    {
        return $this->client->getCrawler()->filter('.md-sidebar nav[data-block="block_1"] a')->each(static fn (Crawler $link): string => trim($link->text()));
    }

    /**
     * @return list<string> the links of the block being written, as the role sees it
     */
    private function previewed(string $definition, string $role = ''): array
    {
        $crawler = $this->client->request('POST', '/admin/blocks/preview', ['definition' => $definition, 'role' => $role]);
        self::assertResponseIsSuccessful();

        return $crawler->filter('nav a')->each(static fn (Crawler $link): string => trim($link->text()));
    }

    /**
     * @return array<string, string>
     */
    private function italian(): array
    {
        $texts = [];
        foreach (self::getContainer()->get(MetadataTranslationsInterface::class)->entries('it') as $entry) {
            if (null !== $entry->translation) {
                $texts[$entry->key] = $entry->translation;
            }
        }
        ksort($texts);

        return $texts;
    }
}
