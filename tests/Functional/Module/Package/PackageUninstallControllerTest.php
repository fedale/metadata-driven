<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Package;

use App\Module\Access\Contract\Permissions;
use App\Module\Metadata\Contract\Event\MetadataChanged;
use App\Module\Metadata\Contract\Event\ObjectDefinitionPurged;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Package\Application\OperationMonitor;
use App\Module\Package\Application\PackageInstaller;
use App\Module\Package\Domain\Repository\PackageInstallationRepository;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordCounterInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Tests\Support\ExamplePackage;
use App\Tests\Support\SignsIn;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Uninstalling a package from the admin, through HTTP.
 */
final class PackageUninstallControllerTest extends WebTestCase
{
    use SignsIn;

    private const string PAGE = '/admin/packages/uninstall?package=acme/shop';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::getContainer()->get(PackageInstaller::class)->install(ExamplePackage::package(), ExamplePackage::DIRECTORY);
    }

    public function testShowsWhatGoesThenUninstallsOnceTheNameIsTyped(): void
    {
        self::signInAsSuperAdmin($this->client);
        self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('tag', ['name' => 'mine']));
        $crawler = $this->client->request('GET', '/admin/packages');
        self::assertSame(self::PAGE, $crawler->selectLink('Uninstall…')->attr('href'));

        $this->client->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('tbody tr:last-child', 'tag 3 1');
        self::assertSelectorTextContains('.md-facts', 'catalogue');

        $this->client->submitForm('Uninstall acme/shop 1.0.0', ['uninstall[name]' => 'acme/shoe']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main form', 'This is not the package\'s name: type acme/shop.');
        self::assertTrue($this->isInstalled());

        $this->client->submitForm('Uninstall acme/shop 1.0.0', ['uninstall[name]' => 'acme/shop']);
        self::assertResponseRedirects('/admin/packages');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'Package acme/shop 1.0.0 uninstalled.');
        self::assertFalse($this->isInstalled());
        self::assertFalse(self::getContainer()->get(MetadataRegistryInterface::class)->hasObject('product'));
    }

    public function testWhatChangedSinceItWasShownIsShownAgain(): void
    {
        self::signInAsSuperAdmin($this->client);
        $form = $this->client->request('GET', self::PAGE)->selectButton('Uninstall acme/shop 1.0.0')->form(['uninstall[name]' => 'acme/shop']);
        self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('tag', ['name' => 'mine']));

        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main .md-flash--warning', 'Something changed since you opened this page');
        self::assertSelectorTextContains('tbody tr:last-child', 'tag 3 1');
        self::assertTrue($this->isInstalled());

        $this->client->submitForm('Uninstall acme/shop 1.0.0', ['uninstall[name]' => 'acme/shop']);
        self::assertResponseRedirects('/admin/packages');
        self::assertFalse($this->isInstalled());
    }

    public function testSaysWhatPreventsItWithNoButton(): void
    {
        self::signInAsSuperAdmin($this->client);
        self::getContainer()->get(MetadataManagerInterface::class)->saveForm('mine', "label: Mine\nobject: product\n");

        $crawler = $this->client->request('GET', self::PAGE);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main .md-flash--error', 'form "mine"');
        self::assertCount(0, $crawler->filter('form[name="uninstall"]'));
        $this->client->request('GET', '/admin/packages/uninstall?package=acme/none');
        self::assertSelectorTextContains('main .md-flash--error', 'acme/none is not installed.');
        $this->client->request('GET', '/admin/packages/uninstall');
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Whoever holds admin.metadata installs, and does not uninstall.
     */
    public function testOnlyASuperAdminUninstalls(): void
    {
        self::signIn($this->client, 'admin@example.com', [Permissions::ADMINISTER]);

        $crawler = $this->client->request('GET', '/admin/packages');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->selectLink('Uninstall…'));
        $this->client->request('GET', self::PAGE);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', self::PAGE, ['uninstall' => ['name' => 'acme/shop']]);
        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->isInstalled());
    }

    /**
     * @param class-string $during
     */
    #[TestWith([MetadataChanged::class], 'its forms are being deleted')]
    #[TestWith([ObjectDefinitionPurged::class], 'its tables are being dropped')]
    public function testStopsWhenAskedTo(string $during): void
    {
        self::signInAsSuperAdmin($this->client);
        $form = $this->client->request('GET', self::PAGE)->selectButton('Uninstall acme/shop 1.0.0')->form(['uninstall[name]' => 'acme/shop']);
        $this->client->disableReboot();
        $asked = false;
        self::getContainer()->get('event_dispatcher')->addListener($during, static function () use (&$asked): void {
            $asked = true;
            self::getContainer()->get(OperationMonitor::class)->cancel('admin@example.com');
        });

        $this->client->submit($form);

        self::assertTrue($asked);
        self::assertResponseRedirects('/admin/packages');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--warning', 'Cancelled: nothing was changed.');
        self::assertTrue($this->isInstalled());
        self::assertTrue(self::getContainer()->get(MetadataRegistryInterface::class)->hasForm('catalogue'));
        foreach (self::getContainer()->get(MetadataRegistryInterface::class)->allObjects() as $object) {
            // Its table is there: counting would fail.
            self::assertGreaterThanOrEqual(0, self::getContainer()->get(RecordCounterInterface::class)->count($object->name));
        }
    }

    private function isInstalled(): bool
    {
        return null !== self::getContainer()->get(PackageInstallationRepository::class)->findByName('acme/shop');
    }
}
