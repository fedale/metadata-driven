<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Record;

use App\Module\Access\Contract\Permissions;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Tests\Support\ReadsSystemAdminLog;
use App\Tests\Support\SignsIn;
use Fedale\SettingBundle\Contract\TenantProviderInterface;
use Fedale\SettingBundle\Manager\SettingsManager;
use Fedale\SettingBundle\Scoped\Scope;
use Fedale\SettingBundle\Scoped\ScopedSettingsWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;

/**
 * The options of the record grids, set for the app, a workspace or an object, under what a view
 * says itself (docs/settings.md, "The grids").
 */
final class GridSettingsTest extends WebTestCase
{
    use ReadsSystemAdminLog;
    use SignsIn;

    /** A cell of the row of headings: that of the filters has no priority. */
    private const string HEADING = 'main th[data-priority]';
    private const string BOARD = "columns: [name, stage]\nboard: { group_by: stage }";

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::signInAsSuperAdmin($this->client);
        $metadata = $this->metadata();
        $metadata->createObject('deal', 'Deal', 'Deals');
        $metadata->createField('deal', 'name', 'text', 'Name', true);
        $metadata->createField('deal', 'stage', 'select', 'Stage', settings: ['options' => [
            ['value' => 'new', 'label' => 'New'], ['value' => 'won', 'label' => 'Won'],
        ]]);
        foreach (['Alpha', 'Beta', 'Gamma', 'Delta', 'Epsilon', 'Zeta'] as $name) {
            self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('deal', ['name' => $name, 'stage' => 'new']));
        }
    }

    public function testTheSpecificLevelWinsOverTheGeneralOne(): void
    {
        self::assertSame(6, $this->rows('/o/deal'));

        $this->store(SettingsManager::GLOBAL_TENANT, ['page_size' => 5]);
        self::assertSame(5, $this->rows('/o/deal'), 'the app');

        $this->save(null, ['page_size' => '4']);
        self::assertSame(4, $this->rows('/o/deal'), 'the workspace');

        $this->save('deal', ['page_size' => '3']);
        self::assertSame(3, $this->rows('/o/deal'), 'the object');

        $this->metadata()->saveView('deal', ViewKind::Grid, 'main', "columns: [name]\npage_size: 2");
        self::assertSame(2, $this->rows('/o/deal'), 'the view');

        // And back, a level at a time.
        $this->metadata()->saveView('deal', ViewKind::Grid, 'main', 'columns: [name]');
        self::assertSame(3, $this->rows('/o/deal'));
        $this->save('deal', ['page_size' => '']);
        self::assertSame(4, $this->rows('/o/deal'));
        $this->save(null, ['page_size' => '']);
        self::assertSame(5, $this->rows('/o/deal'));
    }

    public function testNoOnTheObjectWinsOverYesOnTheWorkspace(): void
    {
        $this->client->request('GET', '/o/deal');
        self::assertSelectorExists('main .gv-export');
        self::assertSelectorExists(self::HEADING.'[data-col-key="name"]');

        $this->save(null, ['show_export' => '0', 'show_thead' => '0']);
        $this->client->request('GET', '/o/deal');
        self::assertSelectorNotExists('main .gv-export');
        self::assertSelectorNotExists(self::HEADING.'[data-col-key="name"]');

        $this->save('deal', ['show_export' => '1']);
        $this->client->request('GET', '/o/deal');
        self::assertSelectorExists('main .gv-export');
        self::assertSelectorNotExists(self::HEADING.'[data-col-key="name"]');
    }

    public function testEveryViewOfTheObjectReadsItsSettings(): void
    {
        $this->metadata()->saveView('deal', ViewKind::Grid, 'main', 'columns: [name]');
        $this->metadata()->saveView('deal', ViewKind::Grid, 'short', "columns: [name]\npage_size: 2");
        $this->metadata()->saveView('deal', ViewKind::Grid, 'other', 'columns: [stage, name]');
        $this->save('deal', ['page_size' => '3']);

        self::assertSame(3, $this->rows('/o/deal'));
        self::assertSame(3, $this->rows('/o/deal/grid/other'));
        self::assertSame(2, $this->rows('/o/deal/grid/short'));
        // Opened from any view, the window sets the object.
        self::assertSelectorExists('[data-gridview-ui-settings-grid-value="record_deal"]');

        self::assertSelectorExists('[data-gridview-ui-settings-url-value="/o/deal/grid-settings"]');

        // It says whose value wins over the object's, and offers no other level.
        $crawler = $this->client->request('GET', '/o/deal/grid-settings');
        self::assertSelectorNotExists('select[name="scope"]');
        self::assertStringContainsString('ignore this: Short.', $crawler->filter('.gv-form-row:has([name="gv_ui_settings[page_size]"])')->text());
        self::assertSelectorTextNotContains('.gv-form-row:has([name="gv_ui_settings[show_thead]"])', 'ignore this');
    }

    public function testAViewMayAskForMoreRowsThanTheCap(): void
    {
        $this->metadata()->saveView('deal', ViewKind::Grid, 'main', "columns: [name]\npage_size: 200");

        $crawler = $this->client->request('GET', '/o/deal');

        self::assertSame('200', trim($crawler->filter('.gv-page-size-select option[selected]')->text()));
    }

    /**
     * @return iterable<string, array{string, string, bool}> the board's YAML, the stored value, whether a board opens
     */
    public static function boards(): iterable
    {
        yield 'a view that says nothing follows the object' => ['', 'board', true];
        yield 'and opens as a table without one' => ['', '', false];
        yield 'a view that says no wins' => [', default: false', 'board', false];
        yield 'a view that says yes wins' => [', default: true', 'table', true];
    }

    #[DataProvider('boards')]
    public function testTheViewDecidesOfItsBoardWhenItSaysSo(string $default, string $stored, bool $board): void
    {
        // The default view has no board: the setting is offered for the one that has.
        $this->metadata()->saveView('deal', ViewKind::Grid, 'main', 'columns: [name]');
        $this->metadata()->saveView('deal', ViewKind::Grid, 'lanes', str_replace(' }', $default.' }', self::BOARD));
        $this->save('deal', ['renderer' => $stored]);

        $this->client->request('GET', '/o/deal/grid/lanes');
        $board ? self::assertSelectorExists('.gv-board') : self::assertSelectorNotExists('.gv-board');

        $this->client->request('GET', '/o/deal');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.gv-board');
    }

    public function testAHiddenTitleStaysForAScreenReader(): void
    {
        $this->save('deal', ['show_title' => '0']);

        $this->client->request('GET', '/o/deal');

        self::assertSelectorNotExists('main .gv-heading');
        self::assertSelectorTextSame('main h1.md-visually-hidden', 'Deals');
    }

    public function testAnotherWorkspaceDoesNotSeeTheSettings(): void
    {
        // Any workspace number but the current one's.
        $this->store(987654, ['page_size' => 2]);

        self::assertSame(6, $this->rows('/o/deal'));
    }

    public function testTheHistoryIsNotARecordGrid(): void
    {
        $this->save(null, ['show_thead' => '0', 'show_columns_menu' => '0']);

        $this->client->request('GET', '/admin/history');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists(self::HEADING.'[data-col-key="at"]');
    }

    public function testAnInvalidValueIsRefused(): void
    {
        $this->submit('deal', ['page_size' => '501']);
        self::assertResponseStatusCodeSame(422);

        $this->submit('deal', ['page_sizes' => '10; 25']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.gv-form-error', 'separated by commas');
        self::assertSame(6, $this->rows('/o/deal'));
    }

    public function testAnEmptyFieldNamesWhatItInheritsAndFromWhere(): void
    {
        $defaults = [
            'page_size' => 'Default · 25',
            'page_sizes' => 'Default · 10, 25, 50, 100',
            'pagination_mode' => 'Default · Numbered pages',
            'show_thead' => 'Default · Yes',
            'reorder_columns' => 'Default · No',
            'filter_auto_bar' => 'Default · Automatic',
            'filter_clear' => 'Default · From the column header',
            'filter_choices_from' => 'Default · 20',
            'show_title' => 'Default · Yes',
            'show_export' => 'Default · Yes',
            'show_page_size' => 'Default · Yes',
            'max_query_length' => 'Default · 4000',
        ];
        foreach ($defaults as $setting => $expected) {
            self::assertSame($expected, $this->inherited('/admin/settings/grids', $setting), $setting);
        }

        $this->store(SettingsManager::GLOBAL_TENANT, ['page_size' => 50, 'show_export' => false]);
        self::assertSame("System's · 50", $this->inherited('/admin/settings/grids', 'page_size'));
        self::assertSame("System's · No", $this->inherited('/o/deal/grid-settings', 'show_export'));

        $this->save(null, ['page_size' => '40']);
        self::assertSame("Workspace's · 40", $this->inherited('/o/deal/grid-settings', 'page_size'));
        // The page's own value does not hide what it would inherit.
        self::assertSame("System's · 50", $this->inherited('/admin/settings/grids', 'page_size'));
    }

    public function testEverySettingHasAGroup(): void
    {
        $crawler = $this->client->request('GET', '/o/deal/grid-settings');
        $labels = $crawler->filter('form[name="gv_ui_settings"] fieldset.md-grid-settings__group')->each(static fn ($group): int => $group->children('.gv-form-row, fieldset, div')->count());
        self::assertSame([5, 7, 7, 7], $labels);

        // The caption is of one object's table.
        $crawler = $this->client->request('GET', '/admin/settings/grids');
        self::assertCount(25, $crawler->filter('form[name="gv_ui_settings"] .md-setting'));
        self::assertSelectorNotExists('[name="gv_ui_settings[caption][en]"]');
    }

    public function testAnObjectOpensAsCardsOrAsAList(): void
    {
        $crawler = $this->client->request('GET', '/o/deal');
        self::assertSelectorNotExists('.gv-view-switcher');
        self::assertSelectorNotExists('.gv-cards');

        // For every object, and the table stays to switch to.
        $this->save(null, ['renderer' => 'card']);
        $crawler = $this->client->request('GET', '/o/deal');
        self::assertCount(6, $crawler->filter('.gv-cards .gv-card'));
        self::assertSame('Alpha', trim($crawler->filter('.gv-card__title')->last()->text()));
        self::assertSame(['Table', 'Cards'], $this->switcher());
        $this->client->clickLink('Table');
        self::assertSelectorExists(self::HEADING.'[data-col-key="name"]');

        $this->save('deal', ['renderer' => 'list']);
        $crawler = $this->client->request('GET', '/o/deal');
        self::assertCount(6, $crawler->filter('.gv-list .gv-list-item'));
        self::assertSame(['Table', 'List'], $this->switcher());
    }

    public function testTheSettingsSayWhatToSwitchTo(): void
    {
        $this->metadata()->saveView('deal', ViewKind::Grid, 'main', 'columns: [name]');
        $this->metadata()->saveView('deal', ViewKind::Grid, 'lanes', self::BOARD);
        $this->client->request('GET', '/o/deal/grid/lanes');
        self::assertSame(['Table', 'Board'], $this->switcher());

        $this->offer(null, ['table', 'card', 'list']);
        $this->client->request('GET', '/o/deal');
        self::assertSame(['Table', 'Cards', 'List'], $this->switcher());
        $this->client->request('GET', '/o/deal/grid/lanes');
        self::assertSame(['Table', 'Cards', 'List'], $this->switcher(), 'the board is not among them');
        $crawler = $this->client->request('GET', '/o/deal/grid-settings');
        self::assertStringContainsString("With none ticked: Workspace's · Table, Cards, List.", $crawler->filter('form')->text());

        // Cards alone: nothing to switch to, and still something to sort and filter with.
        $this->offer('deal', ['card']);
        $this->save('deal', ['renderer' => 'card']);
        $this->client->request('GET', '/o/deal');
        self::assertSelectorNotExists('.gv-view-switcher');
        self::assertSelectorExists('.gv-cards');
        self::assertSelectorExists('main .gv-sort');
        self::assertSelectorExists('main [name^="fedaleForm[name]"]');
        // What is not offered is not opened by its address either.
        $this->client->request('GET', '/o/deal?view=list');
        self::assertSelectorNotExists('.gv-list');
        // What the view says is always there.
        $this->metadata()->saveView('deal', ViewKind::Grid, 'lanes', str_replace(' }', ', default: true }', self::BOARD));
        $this->client->request('GET', '/o/deal/grid/lanes');
        self::assertSelectorExists('.gv-board');
        self::assertSame(['Cards', 'Board'], $this->switcher());
    }

    public function testTheColumnsFoldByPositionUnlessTheViewSays(): void
    {
        $this->metadata()->createField('deal', 'owner', 'text', 'Owner');
        $this->metadata()->createField('deal', 'notes', 'text', 'Notes');
        $this->metadata()->saveView('deal', ViewKind::Grid, 'main', "columns:\n  - name\n  - stage\n  - { field: owner, priority: 0 }\n  - { field: notes, priority: 50 }");
        $crawler = $this->client->request('GET', '/o/deal');
        self::assertSelectorNotExists('[data-controller~="gridview-responsive"]');

        $this->save(null, ['responsive' => '1']);
        $crawler = $this->client->request('GET', '/o/deal');
        self::assertSelectorExists('[data-controller~="gridview-responsive"]');
        $priorities = [];
        foreach (['name', 'stage', 'owner', 'notes'] as $column) {
            $priorities[$column] = $crawler->filter(self::HEADING.\sprintf('[data-col-key="%s"]', $column))->attr('data-priority');
        }
        self::assertSame(['name' => '0', 'stage' => '1', 'owner' => '0', 'notes' => '50'], $priorities);
    }

    public function testTheTextsAreInTheReadersLanguage(): void
    {
        $nothing = '/o/deal?fedaleForm%5Bname%5D=nobody';
        self::assertSame('Default · No records found', $this->client->request('GET', '/admin/settings/grids')->filter('[name="gv_ui_settings[empty_text][en]"]')->attr('placeholder'));

        $this->save(null, ['empty_text][en' => 'Nothing here', 'empty_text][it' => 'Qui niente']);
        $this->save('deal', ['caption][en' => 'Deals <b>of the year</b>']);
        $this->client->request('GET', $nothing);
        self::assertSelectorTextContains('main tbody', 'Nothing here');
        self::assertSelectorTextSame('main table caption', 'Deals <b>of the year</b>');
        self::assertSame("Workspace's · Qui niente", $this->client->request('GET', '/o/deal/grid-settings')->filter('[name="gv_ui_settings[empty_text][it]"]')->attr('placeholder'));

        self::getContainer()->get(UserManagerInterface::class)->changeLocale('admin@example.com', 'it');
        $this->client->request('GET', $nothing);
        self::assertSelectorTextContains('main tbody', 'Qui niente');
        // Not written in Italian: the main language's.
        self::assertSelectorTextSame('main table caption', 'Deals <b>of the year</b>');

        // An object's texts are its own, the languages it lacks included.
        $this->save('deal', ['empty_text][en' => 'No deals']);
        $this->client->request('GET', $nothing);
        self::assertSelectorTextContains('main tbody', 'No deals');

        // Emptied, it inherits.
        $this->save('deal', ['empty_text][en' => '', 'caption][en' => '']);
        $this->client->request('GET', $nothing);
        self::assertSelectorTextContains('main tbody', 'Qui niente');
        self::assertSelectorNotExists('main table caption');

        $this->submit('deal', ['caption][en' => str_repeat('a', 201)]);
        self::assertResponseStatusCodeSame(422);
    }

    public function testAViewsOptionsWinOverItsObjects(): void
    {
        $this->save('deal', ['show_export' => '1', 'show_search' => '0', 'renderer' => 'list', 'empty_text][en' => 'No deals']);
        $this->offer('deal', ['table', 'list']);
        $this->metadata()->saveView('deal', ViewKind::Grid, 'main', 'columns: [name]');
        $this->metadata()->saveView('deal', ViewKind::Grid, 'own', <<<'YAML'
            columns: [name]
            options: { show_export: false, renderer: card, renderers: [table, card], empty_text: Mine }
            YAML);

        $this->client->request('GET', '/o/deal');
        self::assertSelectorExists('.gv-list');
        self::assertSelectorExists('main .gv-export');
        self::assertSame(['Table', 'List'], $this->switcher());

        $this->client->request('GET', '/o/deal/grid/own');
        self::assertSelectorExists('.gv-card');
        self::assertSelectorNotExists('main .gv-export');
        self::assertSame(['Table', 'Cards'], $this->switcher());
        // What it does not say is still its object's.
        self::assertSelectorNotExists('main .gv-global-search');
        $this->client->request('GET', '/o/deal/grid/own?view=table&fedaleForm%5Bname%5D=nobody');
        self::assertSelectorTextContains('main tbody', 'Mine');

        // The window says which views a value does nothing on, under the fields of the app's own too.
        $crawler = $this->client->request('GET', '/o/deal/grid-settings');
        foreach (['show_export', 'renderer', 'renderers', 'empty_text'] as $setting) {
            self::assertStringContainsString('ignore this: Own.', $crawler->filter(\sprintf('#gv_ui_settings_%s', $setting))->ancestors()->first()->text(), $setting);
        }
    }

    public function testAViewOpensAsItsBoardFromItsOptions(): void
    {
        $this->metadata()->saveView('deal', ViewKind::Grid, 'main', self::BOARD."\noptions: { renderer: board }");
        $this->client->request('GET', '/o/deal');
        self::assertSelectorExists('.gv-board');
        $this->client->request('GET', '/o/deal?view=table');
        self::assertSelectorNotExists('.gv-board');
    }

    public function testTheWorkspacesPageListsTheObjectsWithTheirOwn(): void
    {
        $this->client->request('GET', '/admin/settings/grids');
        self::assertSelectorTextSame('.md-side-nav__child[aria-current="page"]', 'Grids');
        self::assertSelectorNotExists('#objects');

        $this->save('deal', ['page_size' => '3', 'show_export' => '0']);

        $crawler = $this->client->request('GET', '/admin/settings/grids');
        self::assertCount(1, $crawler->filter('#objects li'));
        self::assertSelectorExists('#objects a[href="/admin/objects/deal/grids"]');
        self::assertSelectorTextContains('#objects li', 'Rows per page');
        self::assertSelectorTextContains('#objects li', 'Show the export menu');

        $this->save('deal', ['page_size' => '', 'show_export' => '']);
        $this->client->request('GET', '/admin/settings/grids');
        self::assertSelectorNotExists('#objects');
    }

    public function testTheObjectsAdminHasThemToo(): void
    {
        $page = '/admin/objects/deal/grids';
        $this->store(self::getContainer()->get(TenantProviderInterface::class)->getCurrentTenantId(), ['page_size' => 4]);
        self::assertSame("Workspace's · 4", $this->inherited($page, 'page_size'));
        self::assertSelectorTextSame('.md-side-nav__item[aria-current="page"] .md-side-nav__label', 'Grids');

        $this->submitTo($page, ['page_size' => '3']);
        self::assertResponseRedirects($page, 303);
        self::assertSame(3, $this->rows('/o/deal'));
        // One value, whichever page it is read from.
        self::assertSame('3', $this->client->request('GET', '/o/deal/grid-settings')->filter('[name="gv_ui_settings[page_size]"]')->attr('value'));

        $this->submitTo($page, ['page_size' => '501']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#grids-page_size .md-setting__controls li, #grids-page_size .gv-form-error');
        $this->client->request('GET', '/admin/objects/nothing/grids');
        self::assertResponseStatusCodeSame(404);
    }

    public function testEachLevelTakesItsPermission(): void
    {
        $this->client->getCookieJar()->clear();
        self::signIn($this->client, 'builder@example.com', [Permissions::ADMINISTER]);
        $this->client->request('GET', '/o/deal/grid-settings');
        self::assertResponseIsSuccessful();
        foreach (['GET', 'POST'] as $method) {
            $this->client->request($method, '/admin/settings/grids');
            self::assertResponseStatusCodeSame(403);
        }

        $this->client->getCookieJar()->clear();
        self::signIn($this->client, 'keeper@example.com', [Permissions::SETTINGS]);
        $this->client->request('GET', '/admin/settings/grids');
        self::assertResponseIsSuccessful();
        foreach (['GET', 'POST'] as $method) {
            $this->client->request($method, '/o/deal/grid-settings');
            self::assertResponseStatusCodeSame(403);
            $this->client->request($method, '/admin/objects/deal/grids');
            self::assertResponseStatusCodeSame(403);
        }
        // The console is another host's.
        $this->client->request('GET', '/console/settings/grids');
        self::assertFalse($this->client->getResponse()->isSuccessful());
        // Nor does the bundle's window, with its "All grids", answer any more.
        $this->client->request('GET', '/gridview/_settings/', ['scope' => '_global']);
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheSystemAdminSetsTheDefaultsOfEveryWorkspace(): void
    {
        self::createUser('olga@example.com');
        self::getContainer()->get(UserManagerInterface::class)->setSystemAdmin('olga@example.com', true);
        // The workspace's admin, for later.
        $admin = $this->client->getCookieJar()->all();
        $this->client->getCookieJar()->clear();
        $this->client->setServerParameter('HTTP_HOST', 'console.localhost');
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://console.localhost');
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['email' => 'olga@example.com', 'password' => self::PASSWORD]);
        $this->client->request('GET', '/console/settings');
        $this->client->clickLink('Grids');
        self::assertSelectorTextContains('h1', 'System settings');

        $this->submitTo('/console/settings/grids', ['page_size' => '4', 'show_thead' => '0']);
        self::assertResponseRedirects('/console/settings/grids', 303);
        // Read before the next request.
        self::assertSame(['page_size' => ['old' => null, 'new' => 4], 'show_thead' => ['old' => null, 'new' => false]], self::systemAdminLine('settings.system_changed')->context['details']);

        $this->client->getCookieJar()->clear();
        $this->client->setServerParameter('HTTP_HOST', 'localhost');
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        foreach ($admin as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }
        self::assertSame(4, $this->rows('/o/deal'));
        self::assertSame("System's · 4", $this->inherited('/admin/settings/grids', 'page_size'));
    }

    private function rows(string $path): int
    {
        $crawler = $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();

        return $crawler->filter('tbody[id^="gv-tbody-record_deal"] td[data-col-key="name"]')->count();
    }

    /**
     * @param string|null           $object null for the workspace's page
     * @param array<string, string> $values
     */
    private function save(?string $object, array $values): void
    {
        $this->submit($object, $values);
        self::assertResponseStatusCodeSame(303);
    }

    /**
     * @param array<string, string> $values
     */
    private function submit(?string $object, array $values): void
    {
        $this->submitTo(null === $object ? '/admin/settings/grids' : \sprintf('/o/%s/grid-settings', $object), $values);
    }

    /**
     * @param array<string, string> $values
     */
    private function submitTo(string $path, array $values): void
    {
        $crawler = $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();
        $fields = [];
        foreach ($values as $key => $value) {
            $fields[\sprintf('gv_ui_settings[%s]', $key)] = $value;
        }
        $this->client->submit($crawler->filter('form[name="gv_ui_settings"]')->form($fields));
    }

    /**
     * @param list<string> $renderers
     */
    private function offer(?string $object, array $renderers): void
    {
        $form = $this->client->request('GET', null === $object ? '/admin/settings/grids' : \sprintf('/o/%s/grid-settings', $object))->filter('form[name="gv_ui_settings"]')->form();
        foreach (['table', 'card', 'list', 'board'] as $i => $name) {
            $box = $form[\sprintf('gv_ui_settings[renderers][%d]', $i)];
            self::assertInstanceOf(ChoiceFormField::class, $box);
            \in_array($name, $renderers, true) ? $box->tick() : $box->untick();
        }
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(303);
    }

    /**
     * @return list<string> the labels of the buttons
     */
    private function switcher(): array
    {
        return $this->client->getCrawler()->filter('.gv-view-switcher__btn')->each(static fn ($button): string => trim($button->text()));
    }

    /** What an empty field says it inherits. */
    private function inherited(string $path, string $setting): ?string
    {
        $field = $this->client->request('GET', $path)->filter(\sprintf('[name="gv_ui_settings[%s]"]', $setting));

        return 'select' === $field->nodeName() ? trim($field->filter('option[value=""]')->text()) : $field->attr('placeholder');
    }

    /**
     * @param array<string, mixed> $values
     */
    private function store(int $tenant, array $values): void
    {
        self::getContainer()->get(ScopedSettingsWriter::class)->save('gridview.ui', Scope::global(), $values, $tenant);
    }

    private function metadata(): MetadataManagerInterface
    {
        return self::getContainer()->get(MetadataManagerInterface::class);
    }
}
