<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Dashboard;

use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Dashboard\Application\DashboardAdministration;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemKind;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataTranslationsInterface;
use App\Module\Metadata\Contract\WorkspaceNavigationInterface;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The dashboards with the rest of the workspace: listed by the navigation's sections, their texts
 * translated and kept with them as they change.
 */
final class DashboardNavigationAndTextsTest extends WebTestCase
{
    use SignsIn;

    private const string SALES = <<<'YAML'
        label: Sales
        description: How it goes.
        filters:
          - { name: stage, type: choice, label: Stage, fields: { deal: stage } }
        tiles:
          - { type: number, label: Deals, object: deal }
          - { type: table, label: Città più attive, object: deal, group_by: stage }
        YAML;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('deal', 'Deal', 'Deals');
        $metadata->createField('deal', 'stage', 'select', 'Stage', settings: ['options' => [['value' => 'won', 'label' => 'Won']]]);
        $this->administration()->create('sales', self::SALES);
    }

    public function testThePageGroupsTheDashboardsByTheSectionsListingThem(): void
    {
        self::getContainer()->get(WorkspaceRolesInterface::class)->createRole('ROLE_BOSS', null, []);
        $this->administration()->create('team', "label: Team\nroles: [ROLE_BOSS]\ntiles:\n  - { type: number, label: Deals, object: deal }\n");
        $this->administration()->create('other', "label: Elsewhere\ntiles:\n  - { type: number, label: Deals, object: deal }\n");
        self::signInAsSuperAdmin($this->client);
        self::assertSame([['', ['Elsewhere', 'Sales', 'Team']]], $this->sections());

        $navigation = self::getContainer()->get(WorkspaceNavigationInterface::class);
        $navigation->createSection('empty', 'Empty');
        $office = $navigation->createSection('office', 'Office');
        $navigation->addItem($office, NavigationItemKind::Dashboard, $this->dashboard('team')->id);
        $navigation->addItem($office, NavigationItemKind::Dashboard, $this->dashboard('sales')->id);
        self::assertSame([['Office', ['Team', 'Sales']], ['Other', ['Elsewhere']]], $this->sections());
        // The home page lists none of them.
        $this->client->request('GET', '/');
        self::assertSelectorTextNotContains('main', 'Office');

        // Whoever may not see one is not told of it.
        self::signIn($this->client, 'user@example.com');
        self::assertSame([['Office', ['Sales']], ['Other', ['Elsewhere']]], $this->sections());
    }

    public function testItsTextsAreInTheLanguageOfTheReader(): void
    {
        foreach (['label' => 'Vendite', 'description' => 'Come va.', 'filter.stage' => 'Fase', 'tile.deals' => 'Trattative', 'tile.citta_piu_attive' => 'Le città'] as $key => $text) {
            $this->translate('dashboard.sales.'.$key, $text);
        }
        self::signInAsSuperAdmin($this->client);

        $this->client->request('GET', '/d/sales', server: ['HTTP_ACCEPT_LANGUAGE' => 'it']);
        self::assertSelectorTextSame('h1', 'Vendite');
        self::assertSelectorTextContains('main', 'Come va.');
        self::assertSelectorTextContains('main', 'Fase');
        $this->client->request('GET', '/d/sales/tiles/1', server: ['HTTP_ACCEPT_LANGUAGE' => 'it']);
        self::assertSelectorTextContains('turbo-frame', 'Trattative');
        $this->client->request('GET', '/d/sales', server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertSelectorTextSame('h1', 'Sales');
        // On the translations page, from there to the dashboard.
        $this->client->request('GET', '/admin/translations/it');
        self::assertSelectorExists('.md-translations a[href="/admin/dashboards/sales"]');
    }

    public function testTheTranslationsFollowWhatTheyAreOf(): void
    {
        $this->translate('dashboard.sales.label', 'Vendite');
        $this->translate('dashboard.sales.tile.deals', 'Trattative');
        $this->translate('dashboard.sales.tile.citta_piu_attive', 'Le città');

        // A tile renamed where it is keeps its own; one taken away, with it.
        $this->administration()->update($this->dashboard('sales'), "label: Sales\ntiles:\n  - { type: number, label: All deals, object: deal }\n");
        self::assertSame(['dashboard.sales.label' => 'Vendite', 'dashboard.sales.tile.all_deals' => 'Trattative'], $this->italian());

        // Deleted, they are not there for another of the same name.
        $this->administration()->delete('sales');
        $this->administration()->create('sales', self::SALES);
        self::assertSame([], $this->italian());
    }

    public function testTilesOfTheSameLabelHaveKeysOfTheirOwn(): void
    {
        $this->administration()->create('twice', "label: Twice\ntiles:\n  - { type: number, label: Deals, object: deal }\n  - { type: number, label: Deals!, object: deal }\n  - { type: number, label: 総数, object: deal }\n");
        $keys = [];
        foreach (self::getContainer()->get(MetadataTranslationsInterface::class)->entries('it') as $entry) {
            if (str_starts_with($entry->key, 'dashboard.twice.tile.')) {
                $keys[] = $entry->key;
            }
        }

        self::assertCount(3, array_unique($keys));
        self::assertContains('dashboard.twice.tile.deals', $keys);
    }

    private function translate(string $key, string $text): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->translate('it', $key, $text);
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

    /**
     * @return list<array{string, list<string>}> each section's heading and the dashboards under it
     */
    private function sections(): array
    {
        $crawler = $this->client->request('GET', '/dashboards');
        self::assertResponseIsSuccessful();

        return $crawler->filter('.md-home-section:not([aria-labelledby="dashboards-mine"])')->each(static fn (Crawler $section): array => [
            $section->filter('h2')->text(''),
            $section->filter('.md-tile__label')->each(static fn (Crawler $label): string => $label->text()),
        ]);
    }

    private function dashboard(string $name): Dashboard
    {
        return $this->administration()->find($name) ?? self::fail(\sprintf('No dashboard "%s".', $name));
    }

    private function administration(): DashboardAdministration
    {
        return self::getContainer()->get(DashboardAdministration::class);
    }
}
