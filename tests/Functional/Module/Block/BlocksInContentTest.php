<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Block;

use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Block\Application\BlockAdministration;
use App\Module\Block\Application\Layouts;
use App\Module\Block\Domain\Exception\InvalidBlock;
use App\Module\Block\Domain\Model\Area;
use App\Module\Block\Domain\Model\Block;
use App\Module\Block\Domain\Model\Region;
use App\Module\Dashboard\Application\DashboardAdministration;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\Exception\MetadataInputInvalid;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\FormSheetsInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Tests\Support\SignsIn;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Blocks inside the content: a tile of a dashboard, and those a {block:name} token places in a text or
 * in the layout of a form.
 */
final class BlocksInContentTest extends WebTestCase
{
    use SignsIn;

    private const string TILE = "type: tile\nlabel: Deals\ndashboard: numbers\ntile: How many\n";
    private const string LINKS = "type: menu\nlabel: Links\nitems:\n  - { object: deal }\n  - { url: 'https://example.com/help', label: Help }\n";

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $metadata = $this->metadata();
        $metadata->createObject('deal', 'Deal', 'Deals');
        $metadata->createField('deal', 'name', 'text', 'Name');
        self::getContainer()->get(WorkspaceRolesInterface::class)->createRole('ROLE_TEAM', null, []);
        self::getContainer()->get(DashboardAdministration::class)->create('numbers', "label: Numbers\nroles: [ROLE_TEAM]\ntiles:\n  - { type: records, label: The last, object: deal, fields: [name] }\n  - { type: number, label: How many, object: deal }\n");
    }

    public function testATileShowsToWhoeverMayOpenTheDashboardAndReadItsRecords(): void
    {
        $this->placed('deals', self::TILE);
        $read = Permissions::record('deal', RecordAction::Read);
        foreach (['role@example.com' => ['ROLE_TEAM'], 'reader@example.com' => [$read]] as $email => $items) {
            self::signIn($this->client, $email, $items);
            $this->client->request('GET', '/account');
            self::assertSelectorNotExists('[data-block="deals"]', $email);
        }
        self::signIn($this->client, 'both@example.com', ['ROLE_TEAM', $read]);
        $crawler = $this->client->request('GET', '/account');
        self::assertSelectorTextSame('.md-sidebar [data-block="deals"] h2', 'How many');
        $frame = $crawler->filter('[data-block="deals"] turbo-frame');
        self::assertSame('/d/numbers/tiles/2', $frame->attr('src'));

        // The tile answers in the frame that asks for it; what is no frame of a block's is not repeated.
        $id = (string) $frame->attr('id');
        $crawler = $this->client->request('GET', '/d/numbers/tiles/2', server: ['HTTP_TURBO_FRAME' => $id]);
        self::assertSame($id, $crawler->filter('turbo-frame')->attr('id'));
        self::assertSelectorTextSame('.md-dashboard__number', '0');
        foreach (['tile-9', 'block-tile-"><script>', ''] as $other) {
            $crawler = $this->client->request('GET', '/d/numbers/tiles/2', server: ['HTTP_TURBO_FRAME' => $other]);
            self::assertSame('tile-2', $crawler->filter('turbo-frame')->attr('id'));
        }
    }

    public function testTheHeaderHasNoRoomForATile(): void
    {
        $tile = $this->placed('deals', self::TILE);
        $text = $this->placed('welcome', "type: text\nlabel: Hi\ntext: |\n  Hello\n\n  {block:deals}\n");
        self::signInAsSuperAdmin($this->client);
        $crawler = $this->client->request('GET', '/admin/blocks/layout');
        self::assertCount(0, $crawler->filter('#region-header option[value="'.$tile->id.'"]'));
        self::assertCount(1, $crawler->filter('#region-header option[value="'.$text->id.'"]'));
        self::assertCount(1, $crawler->filter('#region-footer option[value="'.$tile->id.'"]'));
        $form = $crawler->filter('#region-header .md-nav-add')->form();
        $this->client->request('POST', '/admin/blocks/layout', ['block' => $tile->id] + $form->getPhpValues());
        self::assertResponseStatusCodeSame(404);

        // The text goes there, without it.
        self::getContainer()->get(Layouts::class)->place(Region::Header, Area::Every, $text->id);
        $this->client->request('GET', '/account');
        self::assertSelectorTextContains('.md-topbar [data-block="welcome"]', 'Hello');
        self::assertSelectorNotExists('.md-topbar [data-block="deals"]');
        self::assertSelectorExists('.md-sidebar [data-block="welcome"] [data-block="deals"]');
    }

    public function testATileFollowsItsDashboard(): void
    {
        $this->placed('deals', self::TILE);
        $this->placed('links', "type: menu\nlabel: Links\nitems:\n  - { dashboard: numbers, label: All }\n");
        $dashboards = self::getContainer()->get(DashboardAdministration::class);
        $source = $this->dashboard('numbers')->source;

        // Another label, in its place; then moved, with one before it.
        $dashboards->update($this->dashboard('numbers'), str_replace('How many', 'All of them', $source));
        self::assertStringContainsString('tile: \'All of them\'', $this->block('deals')->source);
        $dashboards->update($this->dashboard('numbers'), "label: Numbers\ntiles:\n  - { type: number, label: All of them, object: deal }\n");
        self::signInAsSuperAdmin($this->client);
        $crawler = $this->client->request('GET', '/account');
        self::assertSame('/d/numbers/tiles/1', $crawler->filter('[data-block="deals"] turbo-frame')->attr('src'));

        $dashboards->replace($this->dashboard('numbers'), 'figures', $this->dashboard('numbers')->source);
        self::assertStringContainsString('dashboard: figures', $this->block('deals')->source);
        self::assertStringContainsString('dashboard: figures', $this->block('links')->source);

        // Without it there is nothing to show, and no page fails.
        $dashboards->delete('figures');
        $this->client->request('GET', '/account');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-block="deals"]');
    }

    public function testATextPlacesBlocksEachForItsReaders(): void
    {
        $this->create('links', self::LINKS);
        $this->create('deals', self::TILE);
        $this->create('boss', "type: text\nlabel: Boss\nvisible_to: [ROLE_TEAM]\ntext: For the team\n");
        $text = $this->placed('welcome', "type: text\nlabel: Hi\ntext: |\n  **Hello**\n\n  {block:links}\n  {block:boss}\n\n  {block:deals}\n\n  Bye {t:x}\n");
        self::getContainer()->get(Layouts::class)->place(Region::ContentTop, Area::Every, $text->id);

        self::signIn($this->client, 'anna@example.com');
        $crawler = $this->client->request('GET', '/account');
        self::assertSame(['Help'], $crawler->filter('.md-page [data-block="welcome"] nav.md-bar[data-block="links"] a')->each(static fn (Crawler $link): string => trim($link->text())));
        self::assertSelectorExists('.md-sidebar [data-block="welcome"] nav.md-side-nav[data-block="links"]');
        self::assertSelectorNotExists('[data-block="boss"]');
        self::assertSelectorNotExists('[data-block="deals"]');

        self::signIn($this->client, 'team@example.com', ['ROLE_TEAM', Permissions::record('deal', RecordAction::Read)]);
        $crawler = $this->client->request('GET', '/account');
        self::assertSame(['links', 'boss', 'deals'], $crawler->filter('.md-page [data-block="welcome"] [data-block]')->each(static fn (Crawler $block): string => (string) $block->attr('data-block')));
        self::assertSelectorTextContains('.md-page [data-block="welcome"]', 'Hello Deals Help For the team How many');
        // Never one block in the paragraph of another.
        self::assertSelectorNotExists('[data-block="welcome"] p [data-block]');
    }

    #[TestWith(['Hello {block:links}', 'on a line of its own'])]
    #[TestWith(['{block:nothing}', 'there is no block "nothing"'])]
    #[TestWith(['{block:outer}', '"outer" places other blocks'])]
    public function testATextIsRefusedWhatItCanNotPlace(string $text, string $problem): void
    {
        $this->create('links', self::LINKS);
        $this->create('outer', "type: text\nlabel: Outer\ntext: '{block:links}'\n");
        $this->expectException(InvalidBlock::class);
        $this->expectExceptionMessageMatches('/'.preg_quote($problem, '/').'/');
        $this->create('one', "type: text\nlabel: One\ntext: '{$text}'\n");
    }

    public function testNoCircleIsMadeByWritingABlockAgain(): void
    {
        $inner = $this->create('inner', "type: text\nlabel: Inner\ntext: Hello\n");
        $this->create('outer', "type: text\nlabel: Outer\ntext: '{block:inner}'\n");
        foreach (['records' => 'placed in a text (block outer)', 'inner' => '"inner" places other blocks', 'outer' => '"outer" places other blocks'] as $name => $problem) {
            try {
                self::getContainer()->get(BlockAdministration::class)->update($inner, "type: text\nlabel: Inner\ntext: '{block:{$name}}'\n");
                self::fail($name);
            } catch (InvalidBlock $e) {
                self::assertStringContainsString($problem, $e->getMessage());
            }
        }
    }

    public function testTheLayoutsOfTheFormsPlaceBlocks(): void
    {
        $this->create('links', self::LINKS);
        $this->create('deals', self::TILE);
        $metadata = $this->metadata();
        $metadata->saveView('deal', ViewKind::Form, 'main', "<fieldset><legend>Deal</legend>{name}</fieldset>{block:links}\n{ block:deals }", true);
        $metadata->saveForm('order', "object: deal\nlabel: New order\nfields: [name]\nlayout: '<div>{name}</div><div>{block:links}</div>'\n");
        // What a record holds is never read for tokens.
        $deal = self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('deal', ['name' => 'A {block:links}']));

        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/o/deal/'.$deal->id.'/edit');
        self::assertSelectorCount(1, '.md-view-layout nav[data-block="links"]');
        self::assertSelectorCount(1, '.md-view-layout [data-block="deals"] turbo-frame');
        self::assertInputValueSame('record[name]', 'A {block:links}');
        foreach (['/f/order/new', '/f/order/'.$deal->id.'/edit', '/f/order/'.$deal->id] as $page) {
            $this->client->request('GET', $page);
            self::assertResponseIsSuccessful($page);
            self::assertSelectorCount(1, '.md-view-layout nav[data-block="links"]', $page);
        }
        self::assertSelectorTextContains('dd', 'A {block:links}');

        // A portal's page has the form, and no blocks.
        $controls = self::getContainer()->get(FormSheetsInterface::class)->render('order');
        self::assertStringContainsString('[name]', $controls);
        self::assertStringNotContainsString('block', $controls);
    }

    public function testABlockGoesNowhereInsideATag(): void
    {
        $this->create('links', "type: text\nlabel: 'onfocus=alert(1) autofocus'\ntext: Hello\n");
        $metadata = $this->metadata();
        $metadata->translate('en', 'text.help', '{block:links}');
        // Written there it is refused; a text that becomes one is left as it is.
        $metadata->saveView('deal', ViewKind::Form, 'main', '<section title="{t:help}">{name}</section>', true);
        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/o/deal/new');
        self::assertSelectorExists('section[title="{block:links}"]');
        self::assertSelectorNotExists('[data-block="links"]');
        self::assertSelectorNotExists('[autofocus][onfocus]');

        foreach ([
            '<section title="{block:links}">{name}</section>' => 'not inside a tag',
            '{name}{block:nothing}' => '{block:nothing} is no block',
            '{name}{block:links}{block:links}' => 'placed more than once',
        ] as $layout => $problem) {
            try {
                $metadata->saveView('deal', ViewKind::Form, 'main', $layout, true);
                self::fail($layout);
            } catch (MetadataInputInvalid $e) {
                self::assertStringContainsString($problem, implode(' ', array_map(strval(...), array_merge(...array_values($e->errors)))));
            }
        }
    }

    public function testOnlyTheLayoutOfTheFormItselfPlacesBlocks(): void
    {
        $this->create('links', self::LINKS);
        $metadata = $this->metadata();
        $metadata->createObject('line', 'Line', 'Lines');
        $metadata->createField('line', 'what', 'text', 'What');
        $metadata->createField('line', 'deal', 'relation', 'Deal', settings: ['target' => 'deal']);
        try {
            $metadata->saveForm('order', "object: deal\nlabel: Order\nfields: [name]\nsections:\n  - { name: lines, label: Lines, object: line, mode: many, fields: [what], layout: '{what}{block:links}' }\n");
            self::fail('Saved.');
        } catch (MetadataInputInvalid $e) {
            self::assertStringContainsString('not that of a section', implode(' ', array_map(strval(...), array_merge(...array_values($e->errors)))));
        }
    }

    public function testABlockATokenPlacesIsNotDeleted(): void
    {
        $this->create('links', self::LINKS);
        $this->create('welcome', "type: text\nlabel: Hi\ntext: '{block:links}'\n");
        $this->metadata()->saveForm('order', "object: deal\nlabel: New order\nfields: [name]\nlayout: '{name}{block:links}'\n");
        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/admin/blocks/links');
        self::assertSelectorTextContains('.md-form-editor__meta', 'form order, block welcome');
        $this->client->submitForm('Delete the block');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--error', '{block:links} is still placed by form order; block welcome');

        $this->metadata()->saveForm('order', "object: deal\nlabel: New order\nfields: [name]\n");
        self::getContainer()->get(BlockAdministration::class)->delete($this->block('welcome'));
        $this->client->request('GET', '/admin/blocks/links');
        $this->client->submitForm('Delete the block');
        self::assertNull(self::getContainer()->get(BlockAdministration::class)->find('links'));
    }

    public function testTheEditorsOfferTilesAndBlocks(): void
    {
        $this->create('links', self::LINKS);
        $this->create('outer', "type: text\nlabel: Outer\ntext: '{block:links}'\n");
        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/admin/blocks/new?type=tile');
        // It starts from a tile there is, so it can be saved as it is.
        $this->client->submitForm('Save', ['block[name]' => 'first']);
        self::assertStringContainsString("dashboard: numbers\ntile: 'The last'", $this->block('first')->source);

        $catalogue = $this->catalogue('/admin/blocks/outer', 'block-editor');
        self::assertSame(['numbers' => ['label' => 'Numbers', 'tiles' => ['The last', 'How many']]], $catalogue['tiles']);
        self::assertSame(['links', 'manage', 'records', 'shortcuts', 'first'], array_keys((array) $catalogue['blocks']));
        $catalogue = $this->catalogue('/admin/objects/deal/views/new/form', 'form-view-editor');
        self::assertArrayHasKey('outer', (array) $catalogue['blocks']);

        // As a role, whose figures the browser can't ask for.
        $this->client->request('POST', '/admin/blocks/preview', ['definition' => self::TILE, 'role' => 'ROLE_TEAM']);
        self::assertSelectorTextContains('.gv-muted', 'Not shown');
        $this->client->request('POST', '/admin/blocks/preview', ['definition' => self::TILE]);
        self::assertSelectorExists('turbo-frame[src="/d/numbers/tiles/2"]');
        foreach (["dashboard: moon\ntile: A" => 'no dashboard "moon"', "dashboard: numbers\ntile: A" => 'has no tile "A"; it has "The last", "How many"'] as $names => $problem) {
            $this->client->request('POST', '/admin/blocks/preview', ['definition' => "type: tile\nlabel: A\n".$names]);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains('.md-visual__problems', $problem);
        }
    }

    /**
     * @return array<mixed>
     */
    private function catalogue(string $url, string $editor): array
    {
        $crawler = $this->client->request('GET', $url);
        $catalogue = json_decode((string) $crawler->filter(\sprintf('[data-%s-catalogue-value]', $editor))->attr(\sprintf('data-%s-catalogue-value', $editor)), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($catalogue);
        self::assertStringNotContainsString('admin.', (string) $crawler->filter(\sprintf('[data-%s-texts-value]', $editor))->attr(\sprintf('data-%s-texts-value', $editor)));

        return $catalogue;
    }

    private function create(string $name, string $source): Block
    {
        return self::getContainer()->get(BlockAdministration::class)->create($name, $source);
    }

    private function placed(string $name, string $source): Block
    {
        $block = $this->create($name, $source);
        self::getContainer()->get(Layouts::class)->place(Region::Sidebar, Area::Every, $block->id);

        return $block;
    }

    private function block(string $name): Block
    {
        return self::getContainer()->get(BlockAdministration::class)->find($name) ?? throw new \LogicException('No block.');
    }

    private function dashboard(string $name): Dashboard
    {
        return self::getContainer()->get(DashboardAdministration::class)->find($name) ?? throw new \LogicException('No dashboard.');
    }

    private function metadata(): MetadataManagerInterface
    {
        return self::getContainer()->get(MetadataManagerInterface::class);
    }
}
