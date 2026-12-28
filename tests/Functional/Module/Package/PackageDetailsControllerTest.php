<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Package;

use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Package\Application\PackageInstaller;
use App\Module\Package\Application\Source\PackageSources;
use App\Module\Package\Domain\Repository\PackageInstallationRepository;
use App\Tests\Support\ExamplePackage;
use App\Tests\Support\FakePackageServer;
use App\Tests\Support\PublishesPackages;
use App\Tests\Support\PublishesPlacesAndPeople;
use App\Tests\Support\RemovesDirectories;
use App\Tests\Support\SignsIn;
use Fedale\PackageFormat\Archive;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * What a package offered by an index is for and holds, in the list and on its page, before
 * anything is installed.
 */
final class PackageDetailsControllerTest extends WebTestCase
{
    use PublishesPlacesAndPeople;
    use PublishesPackages;
    use RemovesDirectories;
    use SignsIn;

    private const string PAGE = '/admin/packages/available/acme/acme/shop';
    private const string ARCHIVE = 'https://packages.acme.example/acme-shop-1.0.0.tar.gz';

    private KernelBrowser $client;
    private string $directory;

    protected function setUp(): void
    {
        FakePackageServer::reset();
        $this->directory = sys_get_temp_dir().'/md-package-details-'.bin2hex(random_bytes(4));
        mkdir($this->directory);
        $this->client = self::createClient();
        self::signInAsSuperAdmin($this->client);
        // What an earlier run summarized is kept on disk.
        self::getContainer()->get('package.cache')->clear();
    }

    protected function tearDown(): void
    {
        self::removeDirectory($this->directory);
        parent::tearDown();
    }

    public function testTheListAsksForWhatAPackageHoldsThenKeepsIt(): void
    {
        $this->publish(['1.0.0' => $this->archive('1.0.0')]);
        $this->addIndex();

        $crawler = $this->client->request('GET', '/admin/packages/available');
        $frame = $crawler->filter('main turbo-frame[loading="lazy"]');
        self::assertSame(self::PAGE.'/summary', $frame->attr('src'));
        self::assertNotContains(self::ARCHIVE, FakePackageServer::requested());
        self::assertSame(self::PAGE, $crawler->filter('.md-package__actions a:contains("Details")')->attr('href'));

        $this->client->request('GET', (string) $frame->attr('src'));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('turbo-frame#'.$frame->attr('id'));
        self::assertSelectorTextContains('.md-package__title', 'Shop');
        self::assertSelectorTextContains('.md-package__description', 'Products, their categories and their tags.');
        self::assertAnySelectorTextContains('.md-package p', '3 objects');

        // Read once: the list has it from now on, with no download.
        FakePackageServer::serve(self::ARCHIVE, 'gone');
        $this->client->request('GET', '/admin/packages/available');
        self::assertSelectorNotExists('main turbo-frame[src]');
        self::assertSelectorTextContains('.md-package__description', 'Products, their categories and their tags.');
    }

    public function testSaysWhatAPackageCreatesWithoutInstallingIt(): void
    {
        $archive = $this->archive('1.0.0');
        $copy = $this->directory.'/shop-1.0.0';
        file_put_contents($copy.'/README.md', "# Why\n\nSells <script>alert(1)</script> things. ![Logo](https://evil.example/pixel.png) [Site](https://acme.example) [Bad](javascript:alert(1)) [File](docs/more.md)\n");
        (new Archive())->pack($copy, $archive);
        $this->publish(['1.0.0' => $archive]);
        $this->addIndex();

        $crawler = $this->client->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Shop');
        $rows = $crawler->filter('main .md-table tbody tr')->each(static fn ($row): string => $row->text());
        self::assertCount(3, $rows);
        // The products come from a CSV of a header and two lines.
        self::assertContains('Products product '.$this->productFields().' 2', $rows);
        self::assertAnySelectorTextContains('.md-facts dd', 'A few seconds.');
        self::assertSame('/admin/packages/install?package=acme/shop@1.0.0&repo=acme', $crawler->filter('.md-page__actions a')->attr('href'));
        self::assertFalse(self::getContainer()->get(MetadataRegistryInterface::class)->hasObject('product'));

        $readme = $crawler->filter('.md-package__readme');
        self::assertSame('Why', $readme->filter('h3')->text());
        self::assertCount(0, $readme->filter('script, img'));
        self::assertSame(['https://acme.example'], $readme->filter('a')->extract(['href']));
        self::assertStringContainsString('Logo Site Bad File', $readme->text());
    }

    public function testInstallsAPackageWithoutATrial(): void
    {
        $this->publishPlacesAndPeople();
        $this->addIndex();

        $crawler = $this->client->request('GET', '/admin/packages/available/acme/acme/people');
        $form = $crawler->filter('form[data-busy="install_now"]');
        $confirmation = (string) $form->attr('data-turbo-confirm');
        self::assertStringContainsString('Install acme/people 1.0.0 now', $confirmation);
        self::assertStringContainsString('It comes with acme/places 1.3.0.', $confirmation);
        self::assertStringNotContainsString('sample records', $confirmation);

        $this->client->submit($crawler->selectButton('Install now')->form());
        self::assertResponseRedirects('/admin/packages');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'Packages acme/places 1.3.0, acme/people 1.0.0 installed.');
        self::assertTrue(self::getContainer()->get(MetadataRegistryInterface::class)->hasObject('region'));
    }

    public function testAnInstallWithoutATrialSaysWhyItIsRefusedAndChangesNothing(): void
    {
        $this->publish(['1.0.0' => $this->archive('1.0.0')]);
        $this->addIndex();
        self::getContainer()->get(MetadataManagerInterface::class)->createObject('tag', 'Tag', 'Tags');

        $crawler = $this->client->request('GET', self::PAGE);
        $this->client->submit($crawler->selectButton('Install now')->form());

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main .md-flash--error', 'This instance already has an object "tag".');
        self::assertFalse(self::getContainer()->get(MetadataRegistryInterface::class)->hasObject('product'));
        self::assertNull(self::getContainer()->get(PackageInstallationRepository::class)->findByName('acme/shop'));
    }

    public function testShowsItsCategoryAndTags(): void
    {
        $this->publish(['1.0.0' => $this->archive('1.0.0')]);
        $this->addIndex();

        $this->client->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextNotContains('main', 'Category');
        self::assertSelectorNotExists('.md-package-tags');

        FakePackageServer::serve('https://packages.acme.example/search.json', (string) json_encode([
            'categories' => ['commerce' => 'Commerce'],
            'packages' => [['name' => 'acme/shop', 'category' => 'commerce', 'tags' => ['products', 'orders']]],
        ]));
        $crawler = $this->client->request('GET', self::PAGE);
        self::assertAnySelectorTextContains('.md-facts dt', 'Tags');
        self::assertSame('/admin/packages/available?category=commerce', $crawler->selectLink('Commerce')->attr('href'));
        self::assertSame(
            ['/admin/packages/available?tag=products', '/admin/packages/available?tag=orders'],
            $crawler->filter('.md-facts .md-package-tags a')->extract(['href']),
        );
    }

    public function testCountsWhatComesAlong(): void
    {
        $this->publishPlacesAndPeople();
        $this->addIndex();

        $this->client->request('GET', '/admin/packages/available/acme/acme/people');

        self::assertResponseIsSuccessful();
        self::assertAnySelectorTextContains('.md-facts dt', 'Installed along with it');
        // The newest the constraint (^1.0) allows, not 2.0.0.
        self::assertAnySelectorTextContains('.md-facts dd', 'acme/places 1.3.0');
    }

    public function testSaysWhenWhatComesAlongIsNotOffered(): void
    {
        $this->publishFixture('people', '1.0.0');
        $this->serveFixtures();
        $this->addIndex();

        $this->client->request('GET', '/admin/packages/available/acme/acme/people');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main .md-flash--warning', 'No index offers acme/places');
        self::assertSelectorTextNotContains('main', 'Estimated time');
        self::assertSelectorNotExists('form[data-busy="install_now"]');
    }

    public function testAnInstalledPackageHasNothingToInstall(): void
    {
        $this->publish(['1.0.0' => $this->archive('1.0.0')]);
        $this->addIndex();
        self::getContainer()->get(PackageInstaller::class)->install(ExamplePackage::package(), 'test');

        $this->client->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.md-page__actions a');
        self::assertSelectorNotExists('form[data-busy="install_now"]');
        self::assertSelectorTextNotContains('main', 'Estimated time');
    }

    public function testSaysWhyAPackageCannotBeRead(): void
    {
        $this->publish(['1.0.0' => $this->archive('1.0.0')], sha256: str_repeat('0', 64));
        $this->addIndex();

        $this->client->request('GET', self::PAGE.'/summary');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.md-package', 'cannot be read');

        $this->client->request('GET', self::PAGE);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main .md-flash--error', 'its checksum differs');
    }

    public function testIsForAdministratorsOnly(): void
    {
        self::signIn($this->client, 'reader@example.com');

        foreach ([self::PAGE, self::PAGE.'/summary'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403);
        }
    }

    private function addIndex(): void
    {
        self::getContainer()->get(PackageSources::class)->add('acme', self::INDEX, unsigned: true);
    }

    private function productFields(): int
    {
        foreach (ExamplePackage::package()->documents as $document) {
            if ('objects/product.yaml' === $document->path) {
                self::assertIsArray($document->spec['fields']);

                return \count($document->spec['fields']);
            }
        }

        self::fail('The example package has a product.');
    }
}
