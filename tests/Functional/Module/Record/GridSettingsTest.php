<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Record;

use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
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

        $this->save('_global', ['page_size' => '4']);
        self::assertSame(4, $this->rows('/o/deal'), 'the workspace');

        $this->save('record_deal', ['page_size' => '3']);
        self::assertSame(3, $this->rows('/o/deal'), 'the object');

        $this->metadata()->saveView('deal', ViewKind::Grid, 'main', "columns: [name]\npage_size: 2");
        self::assertSame(2, $this->rows('/o/deal'), 'the view');

        // And back, a level at a time.
        $this->metadata()->saveView('deal', ViewKind::Grid, 'main', 'columns: [name]');
        self::assertSame(3, $this->rows('/o/deal'));
        $this->save('record_deal', ['page_size' => '']);
        self::assertSame(4, $this->rows('/o/deal'));
        $this->save('_global', ['page_size' => '']);
        self::assertSame(5, $this->rows('/o/deal'));
    }

    public function testNoOnTheObjectWinsOverYesOnTheWorkspace(): void
    {
        $this->client->request('GET', '/o/deal');
        self::assertSelectorExists('main .gv-export');
        self::assertSelectorExists(self::HEADING.'[data-col-key="name"]');

        $this->save('_global', ['show_export' => '0', 'show_thead' => '0']);
        $this->client->request('GET', '/o/deal');
        self::assertSelectorNotExists('main .gv-export');
        self::assertSelectorNotExists(self::HEADING.'[data-col-key="name"]');

        $this->save('record_deal', ['show_export' => '1']);
        $this->client->request('GET', '/o/deal');
        self::assertSelectorExists('main .gv-export');
        self::assertSelectorNotExists(self::HEADING.'[data-col-key="name"]');
    }

    public function testEveryViewOfTheObjectReadsItsSettings(): void
    {
        $this->metadata()->saveView('deal', ViewKind::Grid, 'main', 'columns: [name]');
        $this->metadata()->saveView('deal', ViewKind::Grid, 'short', "columns: [name]\npage_size: 2");
        $this->metadata()->saveView('deal', ViewKind::Grid, 'other', 'columns: [stage, name]');
        $this->save('record_deal', ['page_size' => '3']);

        self::assertSame(3, $this->rows('/o/deal'));
        self::assertSame(3, $this->rows('/o/deal/grid/other'));
        self::assertSame(2, $this->rows('/o/deal/grid/short'));
        // Opened from any view, the window sets the object.
        self::assertSelectorExists('[data-gridview-ui-settings-grid-value="record_deal"]');

        // One scope per object, which says whose value wins over its own.
        $crawler = $this->client->request('GET', '/gridview/_settings/', ['scope' => 'record_deal']);
        self::assertSame(['_global', 'record_deal'], $crawler->filter('select[name="scope"] option')->extract(['value']));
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
        $this->save('record_deal', ['renderer' => $stored]);

        $this->client->request('GET', '/o/deal/grid/lanes');
        $board ? self::assertSelectorExists('.gv-board') : self::assertSelectorNotExists('.gv-board');

        $this->client->request('GET', '/o/deal');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.gv-board');
    }

    public function testAHiddenTitleStaysForAScreenReader(): void
    {
        $this->save('record_deal', ['show_title' => '0']);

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
        $this->save('_global', ['show_thead' => '0', 'show_columns_menu' => '0']);

        $this->client->request('GET', '/admin/history');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists(self::HEADING.'[data-col-key="at"]');
    }

    public function testAnInvalidValueIsRefused(): void
    {
        $this->submit('record_deal', ['page_size' => '501']);
        self::assertResponseStatusCodeSame(422);

        $this->submit('record_deal', ['page_sizes' => '10; 25']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.gv-form-error', 'separated by commas');
        self::assertSame(6, $this->rows('/o/deal'));
    }

    private function rows(string $path): int
    {
        $crawler = $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();

        return $crawler->filter('tbody[id^="gv-tbody-record_deal"] td[data-col-key="name"]')->count();
    }

    /**
     * @param array<string, string> $values
     */
    private function save(string $scope, array $values): void
    {
        $this->submit($scope, $values);
        self::assertResponseStatusCodeSame(303);
    }

    /**
     * @param array<string, string> $values
     */
    private function submit(string $scope, array $values): void
    {
        $crawler = $this->client->request('GET', '/gridview/_settings/', ['scope' => $scope]);
        self::assertResponseIsSuccessful();
        $fields = [];
        foreach ($values as $key => $value) {
            $fields[\sprintf('gv_ui_settings[%s]', $key)] = $value;
        }
        $this->client->submit($crawler->filter('form[name="gv_ui_settings"]')->form($fields));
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
