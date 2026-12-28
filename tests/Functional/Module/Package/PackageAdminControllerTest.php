<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Package;

use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Package\Application\OperationMonitor;
use App\Module\Package\Application\PackageInstaller;
use App\Module\Package\Application\Source\PackageSources;
use App\Module\Package\Domain\Repository\PackageInstallationRepository;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Tests\Support\ExamplePackage;
use App\Tests\Support\FakePackageServer;
use App\Tests\Support\PublishesPackages;
use App\Tests\Support\PublishesPlacesAndPeople;
use App\Tests\Support\RemovesDirectories;
use App\Tests\Support\SignsIn;
use Fedale\PackageFormat\Archive;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The packages in the admin, through HTTP, as a browser would: the indexes served by the fake
 * package server.
 */
final class PackageAdminControllerTest extends WebTestCase
{
    use PublishesPlacesAndPeople;
    use PublishesPackages;
    use RemovesDirectories;
    use SignsIn;

    private KernelBrowser $client;
    private string $directory;

    protected function setUp(): void
    {
        FakePackageServer::reset();
        $this->directory = sys_get_temp_dir().'/md-admin-packages-'.bin2hex(random_bytes(4));
        mkdir($this->directory);
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::signInAsSuperAdmin($this->client);
    }

    protected function tearDown(): void
    {
        self::removeDirectory($this->directory);
        parent::tearDown();
    }

    public function testAddsAnIndexAndListsWhatItOffers(): void
    {
        $this->publish(['1.0.0' => $this->archive('1.0.0')]);

        $this->client->request('GET', '/admin/packages/indexes');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Add the index', ['index[name]' => 'acme', 'index[url]' => self::INDEX, 'index[unsigned]' => true]);
        self::assertResponseRedirects('/admin/packages/indexes');

        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'Index "acme" added.');
        self::assertAnySelectorTextContains('table', 'No: accepted unsigned');
        // What it offers is on Available, with its link.
        $crawler = $this->client->request('GET', '/admin/packages/available');
        self::assertSame('/admin/packages/install?package=acme/shop@1.0.0&repo=acme', $crawler->filter('a:contains("Try and preview…")')->attr('href'));
    }

    public function testFiltersWhatTheIndexesOfferByCategoryAndTag(): void
    {
        $this->publishPlacesAndPeople();
        FakePackageServer::serve('https://packages.acme.example/search.json', (string) json_encode([
            'categories' => ['geography' => 'Geography', 'people' => 'People', 'unused' => 'Unused'],
            'packages' => [
                ['name' => 'acme/places', 'category' => 'geography', 'tags' => ['italy', 'regions']],
                ['name' => 'acme/people', 'category' => 'people', 'tags' => ['italy', '<b>']],
            ],
        ]));
        self::getContainer()->get(PackageSources::class)->add('acme', self::INDEX, unsigned: true);

        $crawler = $this->client->request('GET', '/admin/packages/available');
        self::assertSame(['All 2', 'Geography 1', 'People 1'], $crawler->filter('.md-package-filter')->each(static fn ($link): string => $link->text()));
        self::assertSelectorTextSame('.md-package-filter[aria-current]', 'All 2');
        self::assertCount(2, $crawler->filter('turbo-frame.md-package'));
        // A tag that is not a name is left out.
        self::assertCount(3, $crawler->filter('.md-package-tags a'));

        $crawler = $this->client->clickLink('Geography 1');
        self::assertSelectorTextSame('.md-package-filter[aria-current]', 'Geography 1');
        self::assertSame(['acme/places'], $crawler->filter('turbo-frame.md-package code')->each(static fn ($code): string => $code->text()));

        // A tag stays within the category chosen, and is taken off by its own link.
        $this->client->clickLink('#regions');
        self::assertSame('category=geography&tag=regions', $this->client->getRequest()->getQueryString());
        self::assertSelectorExists('.md-package-filter[aria-label="Remove the tag regions"][href="/admin/packages/available?category=geography"]');

        $crawler = $this->client->request('GET', '/admin/packages/available?tag=italy');
        self::assertCount(2, $crawler->filter('turbo-frame.md-package'));

        $this->client->request('GET', '/admin/packages/available?category=people&tag=regions');
        self::assertAnySelectorTextContains('main p', 'No package matches.');
    }

    public function testListsThePackagesOfAnIndexThatDoesNotClassifyThem(): void
    {
        $this->publish(['1.0.0' => $this->archive('1.0.0')]);
        self::getContainer()->get(PackageSources::class)->add('acme', self::INDEX, unsigned: true);

        foreach ([null, 'not json', '{"categories": ["x"], "packages": [1, {"name": "acme/shop", "category": "x", "tags": "y"}]}'] as $file) {
            if (null !== $file) {
                FakePackageServer::serve('https://packages.acme.example/search.json', $file);
            }
            $crawler = $this->client->request('GET', '/admin/packages/available');
            self::assertResponseIsSuccessful();
            self::assertCount(1, $crawler->filter('turbo-frame.md-package'));
            self::assertSelectorNotExists('.md-package-filters');
            self::assertSelectorNotExists('.md-package-tags');
        }
    }

    public function testRefusesAnIndexWithoutKeyOrConsent(): void
    {
        $this->publish(['1.0.0' => $this->archive('1.0.0')]);

        $this->client->request('GET', '/admin/packages/indexes');
        $this->client->submitForm('Add the index', ['index[name]' => 'acme', 'index[url]' => self::INDEX]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.gv-form-errors', 'accept it unsigned (--unsigned)');
    }

    public function testPreviewsAnInstallThenInstalls(): void
    {
        $this->publish(['1.0.0' => $this->archive('1.0.0')]);
        self::getContainer()->get(PackageSources::class)->add('acme', self::INDEX, unsigned: true);

        $crawler = $this->client->request('GET', '/admin/packages/install?package=acme/shop@1.0.0&repo=acme');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.md-facts', 'category, product, tag');
        // However slowly the index answers, the download ends.
        self::assertNotSame([], FakePackageServer::requests());
        foreach (FakePackageServer::requests() as [, $url, $options]) {
            self::assertEquals(120, $options['max_duration'] ?? null, $url);
        }
        // The preview is a trial: nothing is installed yet, and it says so.
        self::assertSelectorTextContains('main .md-flash--warning', 'Not installed yet.');
        self::assertSelectorNotExists('input[name="install[samples]"]');
        self::assertFalse(self::getContainer()->get(MetadataRegistryInterface::class)->hasObject('product'));

        $this->client->submit($crawler->selectButton('Confirm and install acme/shop 1.0.0')->form());
        self::assertResponseRedirects('/admin/packages');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'Package acme/shop 1.0.0 installed.');
        self::assertSame('1.0.0', self::getContainer()->get(PackageInstallationRepository::class)->findByName('acme/shop')?->getVersion());
    }

    /**
     * The checkbox is there only for a package with samples, and not ticked.
     */
    public function testLoadsTheSampleRecordsOnlyWhenTicked(): void
    {
        $archive = $this->archive('1.0.0');
        $copy = $this->directory.'/shop-1.0.0';
        file_put_contents($copy.'/seeds/tag_sample.yaml', "format: metadata-driven/v2\nkind: Seed\nid: acme.seed.tag_sample\nspec:\n  object: acme.tag\n  mode: sample\n  records:\n    - { _key: one, name: Sample one }\n    - { _key: two, name: Sample two }\n");
        (new Archive())->pack($copy, $archive);
        $this->publish(['1.0.0' => $archive]);
        self::getContainer()->get(PackageSources::class)->add('acme', self::INDEX, unsigned: true);

        $this->client->request('GET', '/admin/packages/available/acme/acme/shop');
        self::assertAnySelectorTextContains('.md-facts dt', 'Sample records');
        self::assertSelectorExists('form[data-busy="install_now"][data-turbo-confirm*="Its sample records are not loaded"]');

        $crawler = $this->client->request('GET', '/admin/packages/install?package=acme/shop@1.0.0&repo=acme');
        self::assertSelectorTextContains('main form', 'Load the sample records too (2)');
        $form = $crawler->selectButton('Confirm and install acme/shop 1.0.0')->form();
        $box = $form['install[samples]'];
        self::assertInstanceOf(ChoiceFormField::class, $box);
        self::assertFalse($box->hasValue());
        $box->tick();
        $this->client->submit($form);

        self::assertResponseRedirects('/admin/packages');
        self::assertNotNull(self::getContainer()->get(RecordFinderInterface::class)->findBy('tag', 'name', 'Sample two'));
    }

    public function testPreviewsAndInstallsAPackageWithTheRequirementsItComesWith(): void
    {
        $this->publishPlacesAndPeople();
        self::getContainer()->get(PackageSources::class)->add('acme', self::INDEX, unsigned: true);

        $crawler = $this->client->request('GET', '/admin/packages/install?package=acme/people&repo=acme');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'acme/people requires packages this instance does not have: they are installed with it, first.');
        self::assertSame(['acme/places 1.3.0', 'acme/people 1.0.0'], $crawler->filter('h2')->each(static fn ($heading): string => $heading->text()));
        // Every package of the chain says which index it comes from.
        self::assertSelectorTextContains('main', 'From '.self::INDEX);
        self::assertFalse(self::getContainer()->get(MetadataRegistryInterface::class)->hasObject('region'));

        $this->client->submit($crawler->selectButton('Confirm and install acme/people 1.0.0, with what it requires')->form());
        self::assertResponseRedirects('/admin/packages');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'Packages acme/places 1.3.0, acme/people 1.0.0 installed.');
        self::assertSame('1.3.0', self::getContainer()->get(PackageInstallationRepository::class)->findByName('acme/places')?->getVersion());
    }

    public function testResolvesTheConflictsOfAnUpgradeOneByOne(): void
    {
        $this->publish(['1.0.0' => $this->archive('1.0.0'), '1.1.0' => $this->archive('1.1.0', tagLabel: 'Label')]);
        self::getContainer()->get(PackageSources::class)->add('acme', self::INDEX, unsigned: true);
        self::getContainer()->get(PackageInstaller::class)->install(ExamplePackage::package(), self::INDEX);
        self::getContainer()->get(MetadataManagerInterface::class)->relabelObject('tag', 'Keyword', 'Keywords');

        $crawler = $this->client->request('GET', '/admin/packages/upgrade?package=acme/shop@1.1.0&repo=acme');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('legend', 'objects/tag.yaml: change object acme.tag');
        self::assertSelectorTextContains('.md-columns', 'label: Keyword');
        self::assertSelectorTextContains('.md-columns', 'label: Label');

        $this->client->submit($crawler->selectButton('Upgrade to 1.1.0')->form(['upgrade[c0]' => 'overwrite']));
        self::assertResponseRedirects('/admin/packages');
        self::assertSame('Label', self::getContainer()->get(MetadataRegistryInterface::class)->getObject('tag')->labelSingular);
    }

    public function testOffersTheUpgradeOfAnInstalledPackage(): void
    {
        $this->publish(['1.0.0' => $this->archive('1.0.0'), '1.1.0' => $this->archive('1.1.0')]);
        self::getContainer()->get(PackageSources::class)->add('acme', self::INDEX, unsigned: true);
        self::getContainer()->get(PackageInstaller::class)->install(ExamplePackage::package(), self::INDEX);

        // The page does not wait for the indexes: its frame asks for the table with what they offer.
        $asked = \count(FakePackageServer::requests());
        $crawler = $this->client->request('GET', '/admin/packages');
        self::assertCount($asked, FakePackageServer::requests());
        self::assertSelectorNotExists('a:contains("Upgrade to")');
        $frame = $crawler->filter('turbo-frame#packages-installed[target="_top"]');

        $crawler = $this->client->request('GET', (string) $frame->attr('src'));
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('turbo-frame#packages-installed[src]');
        $link = $crawler->filter('turbo-frame#packages-installed a:contains("Upgrade to 1.1.0…")');
        self::assertSame('/admin/packages/upgrade?package=acme/shop@1.1.0&repo=acme', $link->attr('href'));

        $crawler = $this->client->click($link->link());
        $this->client->submit($crawler->selectButton('Upgrade to 1.1.0')->form());
        self::assertResponseRedirects('/admin/packages');
        $this->client->request('GET', '/admin/packages/updates');
        self::assertSelectorTextContains('#packages-installed', '1.1.0');
        self::assertSelectorNotExists('a:contains("Upgrade to")');
    }

    /**
     * A package installed from a file: the one index offering it, never one of two.
     */
    public function testOffersTheUpgradeOfAPackageFromElsewhereWhenOneIndexHasIt(): void
    {
        $this->publish(['1.1.0' => $this->archive('1.1.0')]);
        $sources = self::getContainer()->get(PackageSources::class);
        $sources->add('acme', self::INDEX, unsigned: true);
        self::getContainer()->get(PackageInstaller::class)->install(ExamplePackage::package(), 'shop.tar.gz');

        $this->client->request('GET', '/admin/packages/updates');
        self::assertSelectorExists('a:contains("Upgrade to 1.1.0…")');

        $other = 'https://other.example/index.json';
        FakePackageServer::serve($other, (string) file_get_contents($this->directory.'/index.json'));
        $sources->add('other', $other, unsigned: true);
        $this->client->request('GET', '/admin/packages/updates');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a:contains("Upgrade to")');

        // Nor while one of them cannot be read: it may offer the package too.
        FakePackageServer::answer($other, static fn (): MockResponse => new MockResponse('', ['http_code' => 503]));
        $this->client->request('GET', '/admin/packages/updates');
        self::assertSelectorNotExists('a:contains("Upgrade to")');
        self::assertSelectorTextContains('#packages-installed p', $other.' answered 503.');
    }

    public function testListsWhatIsInstalledWhenAnIndexCannotBeRead(): void
    {
        $this->publish(['1.1.0' => $this->archive('1.1.0')]);
        self::getContainer()->get(PackageSources::class)->add('acme', self::INDEX, unsigned: true);
        self::getContainer()->get(PackageInstaller::class)->install(ExamplePackage::package(), self::INDEX);
        FakePackageServer::reset();

        $this->client->request('GET', '/admin/packages/updates');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#packages-installed td', 'acme/shop');
        self::assertSelectorTextContains('#packages-installed p', 'Newer versions may be missing from this list: '.self::INDEX);
    }

    public function testRemovesAnIndex(): void
    {
        $this->publish(['1.0.0' => $this->archive('1.0.0')]);
        self::getContainer()->get(PackageSources::class)->add('acme', self::INDEX, unsigned: true);

        $this->client->request('GET', '/admin/packages/indexes');
        $this->client->submitForm('Remove');

        self::assertResponseRedirects('/admin/packages/indexes');
        self::assertSame([], self::getContainer()->get(PackageSources::class)->indexes());
    }

    public function testEachPageOfThePackagesHasItsEntryInTheSidebar(): void
    {
        $this->publish(['1.0.0' => $this->archive('1.0.0')]);
        self::getContainer()->get(PackageSources::class)->add('acme', self::INDEX, unsigned: true);

        $crawler = $this->client->request('GET', '/admin/packages');
        self::assertSame(['Install', 'Installed', 'Available', 'Indexes'], $crawler->filter('details.md-side-nav__group[open] .md-side-nav__child')->reduce(static fn ($link): bool => str_starts_with((string) $link->attr('href'), '/admin/packages'))->each(static fn ($link): string => trim($link->text())));
        foreach ([
            '/admin/packages' => 'Installed',
            '/admin/packages/install' => 'Install',
            '/admin/packages/available' => 'Available',
            '/admin/packages/indexes' => 'Indexes',
            '/admin/packages/export' => 'Installed',
            '/admin/packages/install?package=acme/shop@1.0.0&repo=acme' => 'Install',
        ] as $url => $current) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertSelectorTextSame('.md-side-nav__child[aria-current="page"]', $current, $url);
        }
        // The Install page: an archive to upload, or a package named from an index.
        $crawler = $this->client->request('GET', '/admin/packages/install');
        self::assertSame(['From an archive', 'From an index'], $crawler->filter('main h2')->each(static fn ($heading): string => $heading->text()));
        $this->client->submit($crawler->selectButton('Try the install')->form(['package' => 'acme/shop', 'repo' => 'acme']));
        self::assertSelectorExists('button:contains("Confirm and install acme/shop 1.0.0")');
    }

    /**
     * A trial install takes minutes for a large package: it starts on a click only, never on
     * Turbo's prefetch when the link is hovered, and the page says that it is running.
     */
    public function testShowsThatAPackageIsBeingCheckedThenInstalled(): void
    {
        $this->publish(['1.0.0' => $this->archive('1.0.0')]);
        self::getContainer()->get(PackageSources::class)->add('acme', self::INDEX, unsigned: true);

        $this->client->request('GET', '/admin/packages/available');
        self::assertSelectorExists('a[data-busy="check"][data-turbo-prefetch="false"]:contains("Try and preview…")');
        self::assertSelectorExists('dialog[data-controller="busy"]:not([open]) [data-kind="check"]:contains("Step 1 of 2")');

        $this->client->request('GET', '/admin/packages/install');
        self::assertSelectorCount(2, 'main form[data-busy="check"]');
        self::assertSelectorExists('dialog[data-controller="busy"]');

        $this->client->request('GET', '/admin/packages/install?package=acme/shop@1.0.0&repo=acme');
        self::assertSelectorExists('form[data-busy="install"]');
        self::assertSelectorExists('dialog[data-controller="busy"]:not([open]) [data-kind="install"]:contains("Step 2 of 2")');
    }

    public function testStopsATrialAndAnInstallWhileTheyRun(): void
    {
        $this->publish(['1.0.0' => $this->archive('1.0.0')]);
        self::getContainer()->get(PackageSources::class)->add('acme', self::INDEX, unsigned: true);
        $install = '/admin/packages/install?package=acme/shop@1.0.0&repo=acme';
        $crawler = $this->client->request('GET', $install);
        $form = $crawler->selectButton('Confirm and install acme/shop 1.0.0')->form();
        $token = (string) $crawler->filter('dialog[data-controller="busy"] input[name="_token"]')->attr('value');

        // Asked with nothing running: it stops nothing that starts later.
        $this->client->request('POST', '/admin/packages/cancel', ['_token' => $token]);
        self::assertResponseStatusCodeSame(204);
        $this->client->request('GET', $install);
        self::assertResponseIsSuccessful();
        $this->client->request('POST', '/admin/packages/cancel', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(422);

        // Asked while the package is downloaded.
        $index = (string) file_get_contents($this->directory.'/index.json');
        FakePackageServer::answer(self::INDEX, static function () use ($index): MockResponse {
            self::getContainer()->get(OperationMonitor::class)->cancel('admin@example.com');

            return new MockResponse($index);
        });
        foreach ([fn () => $this->client->request('GET', $install), fn () => $this->client->submit($form)] as $run) {
            $run();
            self::assertResponseRedirects('/admin/packages/available');
            self::assertFalse(self::getContainer()->get(MetadataRegistryInterface::class)->hasObject('product'));
            self::assertNull(self::getContainer()->get(PackageInstallationRepository::class)->findByName('acme/shop'));
        }
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--warning', 'Cancelled: nothing was changed.');
    }

    public function testSaysWhatItIsAt(): void
    {
        $monitor = self::getContainer()->get(OperationMonitor::class);
        $monitor->begin('admin@example.com');
        try {
            $monitor->package('acme/shop');
            $monitor->item('object', 'product', 2);
            $monitor->item('object', 'tag', 2);
            // The same field again, for its condition: one.
            $monitor->item('field', 'product.sku');
            $monitor->item('field', 'product.sku');
            for ($i = 0; $i < 1500; ++$i) {
                $monitor->record('product', 2000);
            }
            $monitor->phase(OperationMonitor::FINISHING);

            $this->client->request('GET', '/admin/packages/progress');
            self::assertResponseIsSuccessful();
            /** @var array{rows: list<array{text: string, count: string, names: string}>} $progress */
            $progress = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame([
                ['Downloading and checking the package', '', ''],
                ['Objects', '2 of 2', 'product, tag'],
                ['Fields', '1', 'product.sku'],
                ['Records of product', '1,500 of 2,000', ''],
                ['Recording what the package owns', '', ''],
            ], array_map(static fn (array $row): array => [$row['text'], $row['count'], $row['names']], $progress['rows']));
        } finally {
            $monitor->end();
        }

        $this->client->request('GET', '/admin/packages/progress');
        self::assertJsonStringEqualsJsonString('{"rows": []}', (string) $this->client->getResponse()->getContent());
    }

    public function testNamesPackagesNeverPaths(): void
    {
        $this->client->request('GET', '/admin/packages/install?package=/var/www/packages/shop');

        self::assertResponseStatusCodeSame(404);
    }

    public function testIsForAdministratorsOnly(): void
    {
        self::signIn($this->client, 'reader@example.com');

        foreach (['/admin/packages', '/admin/packages/updates'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403, $url);
        }
    }
}
