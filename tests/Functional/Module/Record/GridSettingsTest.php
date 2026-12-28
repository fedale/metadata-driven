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
use Fedale\SettingBundle\Manager\SettingsManager;
use Fedale\SettingBundle\Scoped\Scope;
use Fedale\SettingBundle\Scoped\ScopedSettingsWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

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
        self::assertCount(21, $crawler->filter('form[name="gv_ui_settings"] fieldset :is(input, select)'));

        // The board is a view's: chosen per object, never for them all.
        $crawler = $this->client->request('GET', '/admin/settings/grids');
        self::assertCount(21, $crawler->filter('form[name="gv_ui_settings"] .md-setting :is(input, select)'));
        self::assertSelectorNotExists('[name="gv_ui_settings[renderer]"]');
    }

    public function testTheWorkspacesPageListsTheObjectsWithTheirOwn(): void
    {
        $this->client->request('GET', '/admin/settings/grids');
        self::assertSelectorTextSame('.md-side-nav__child[aria-current="page"]', 'Grids');
        self::assertSelectorNotExists('#objects');

        $this->save('deal', ['page_size' => '3', 'show_export' => '0']);

        $crawler = $this->client->request('GET', '/admin/settings/grids');
        self::assertCount(1, $crawler->filter('#objects li'));
        self::assertSelectorExists('#objects a[href="/o/deal"]');
        self::assertSelectorTextContains('#objects li', 'Rows per page');
        self::assertSelectorTextContains('#objects li', 'Show the export menu');

        $this->save('deal', ['page_size' => '', 'show_export' => '']);
        $this->client->request('GET', '/admin/settings/grids');
        self::assertSelectorNotExists('#objects');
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
