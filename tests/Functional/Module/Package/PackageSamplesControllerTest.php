<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Package;

use App\Module\Access\Contract\Permissions;
use App\Module\Package\Application\PackageInstaller;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Tests\Support\ExamplePackage;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Loading and removing the sample records of an installed package from the admin, through HTTP.
 */
final class PackageSamplesControllerTest extends WebTestCase
{
    use SignsIn;

    private const string LOAD = '/admin/packages/samples/load?package=acme/desk';
    private const string REMOVE = '/admin/packages/samples/remove?package=acme/desk';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::getContainer()->get(PackageInstaller::class)->install(ExamplePackage::desk(), ExamplePackage::DESK);
    }

    /**
     * Whoever installs packages does both, but for the samples somebody changed.
     */
    public function testLoadsThenRemovesThoseNobodyChanged(): void
    {
        self::signIn($this->client, 'admin@example.com', [Permissions::ADMINISTER]);
        $crawler = $this->client->request('GET', '/admin/packages');
        self::assertSame(self::LOAD, $crawler->selectLink('Load…')->attr('href'));

        $this->client->request('GET', self::LOAD);
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Load the 6 sample records');
        self::assertResponseRedirects('/admin/packages');
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', '6 sample records of acme/desk loaded.');
        self::assertSame(self::REMOVE, $crawler->selectLink('Remove…')->attr('href'));
        self::assertSame(3, $this->recordsOf('ticket'));

        $this->client->request('GET', self::LOAD);
        $this->client->submitForm('Load the 6 sample records');
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main .md-flash--error', 'are here already');

        $crawler = $this->client->request('GET', self::REMOVE);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('tbody tr:nth-child(2)', 'ticket 3 0 0');
        self::assertCount(0, $crawler->filter('main a[href*="all=1"]'));
        $this->client->submitForm('Remove 6 sample records');
        self::assertResponseRedirects('/admin/packages');
        self::assertSame(0, $this->recordsOf('ticket'));

        $this->client->request('GET', self::REMOVE.'&all=1');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', self::REMOVE.'&all=1', ['remove' => ['name' => 'acme/desk']]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testASuperAdminRemovesAllOfThemOnceTheNameIsTyped(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', self::LOAD);
        $this->client->submitForm('Load the 6 sample records');
        $bob = self::getContainer()->get(RecordFinderInterface::class)->findBy('customer', 'name', "Bob's Garage");
        self::assertNotNull($bob);
        self::getContainer()->get(RecordManagerInterface::class)->update($bob->id, new RecordInput('customer', ['name' => 'Bob']));

        $this->client->request('GET', self::REMOVE);
        self::assertSelectorTextContains('tbody tr:first-child', 'customer 1 1 0');
        $form = $this->client->clickLink('Remove all of them, those changed here too…')->selectButton('Remove 6 sample records')->form(['remove[name]' => 'acme/desk']);
        self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('ticket', ['title' => 'Mine', 'customer' => $bob->id]));

        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main .md-flash--warning', 'Something changed since you opened this page');
        self::assertSelectorTextContains('tbody tr:nth-child(2)', 'ticket 3 0 1 0');
        self::assertSame(4, $this->recordsOf('ticket'));

        $this->client->submitForm('Remove 6 sample records', ['remove[name]' => 'acme/disk']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main form', 'type acme/desk');
        $this->client->submitForm('Remove 6 sample records', ['remove[name]' => 'acme/desk']);
        self::assertResponseRedirects('/admin/packages');
        self::assertSame([0, 0, 2], [$this->recordsOf('ticket'), $this->recordsOf('customer'), $this->recordsOf('topic')]);
    }

    public function testAnswersForNoPackageOrNoRight(): void
    {
        self::signIn($this->client, 'member@example.com', []);
        foreach ([self::LOAD, self::REMOVE] as $page) {
            $this->client->request('GET', $page);
            self::assertResponseStatusCodeSame(403);
        }
        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/admin/packages/samples/load?package=acme/none');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', self::REMOVE);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main .md-flash--error', 'No sample records of acme/desk are loaded here.');
    }

    private function recordsOf(string $object): int
    {
        // Whoever is signed in may read none.
        return iterator_count(self::getContainer()->get(RecordFinderInterface::class)->each($object));
    }
}
