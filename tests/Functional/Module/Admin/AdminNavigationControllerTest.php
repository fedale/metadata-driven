<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Admin;

use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Dashboard\Contract\WorkspaceDashboardsInterface;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemDto;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemKind;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\WorkspaceNavigationInterface;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;

/**
 * /admin/navigation: the sections of the home page made, filled, ordered and deleted, and the
 * objects hidden from it.
 */
final class AdminNavigationControllerTest extends WebTestCase
{
    use SignsIn;

    private KernelBrowser $client;

    private string $product;

    private string $category;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $manager = self::getContainer()->get(MetadataManagerInterface::class);
        $this->product = $manager->createObject('product', 'Product', 'Products');
        $this->category = $manager->createObject('category', 'Category', 'Categories');
    }

    public function testBuildsTheNavigation(): void
    {
        self::signInAsSuperAdmin($this->client);

        $this->client->request('GET', '/admin/navigation');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Create the section', ['name' => 'shop', 'label' => 'Shop']);
        $this->client->followRedirect();
        $this->client->submitForm('Add', ['target' => 'object:'.$this->category]);
        $this->client->followRedirect();
        $this->client->submitForm('Add', ['target' => 'object:'.$this->product]);
        $crawler = $this->client->followRedirect();
        // The category down: the product first.
        $this->client->submit($crawler->filter('ol li')->first()->selectButton('Down')->form());
        $this->client->followRedirect();
        $this->client->submitForm('Rename', ['label' => 'Store']);
        $this->client->followRedirect();

        $sections = $this->navigation()->sections();
        self::assertSame([['shop', 'Store']], array_map(static fn ($section): array => [$section->name, $section->label], $sections));
        self::assertSame([$this->product, $this->category], array_map(static fn (NavigationItemDto $item): string => $item->targetId, $sections[0]->items));
    }

    public function testPutsADashboardIntoASection(): void
    {
        $dashboards = self::getContainer()->get(WorkspaceDashboardsInterface::class);
        $stock = $dashboards->create('stock', ['label' => 'Stock', 'tiles' => [['type' => 'number', 'label' => 'Products', 'object' => 'product']]]);
        $shop = $this->navigation()->createSection('shop', 'Shop');
        self::signInAsSuperAdmin($this->client);

        $this->client->request('GET', '/admin/navigation');
        $this->client->submitForm('Add', ['target' => 'dashboard:'.$stock]);
        $this->client->followRedirect();

        self::assertSelectorTextSame('.md-nav-section ol .md-nav-item__label', 'Stock stock (Dashboard)');
        self::assertEquals([[NavigationItemKind::Dashboard, $stock]], array_map(static fn (NavigationItemDto $item): array => [$item->kind, $item->targetId], $this->navigation()->sections()[0]->items));
        // Deleted, it leaves its section.
        $dashboards->delete($stock);
        self::assertSame([], $this->navigation()->sections()[0]->items);
        $this->client->request('GET', '/admin/navigation');
        self::assertResponseIsSuccessful();
        self::assertSame($shop, $this->navigation()->sections()[0]->id);
    }

    public function testHidesTheObjectsInNoSection(): void
    {
        $shop = $this->navigation()->createSection('shop', 'Shop');
        $this->navigation()->addItem($shop, NavigationItemKind::Object, $this->product);
        self::signInAsSuperAdmin($this->client);

        $crawler = $this->client->request('GET', '/admin/navigation');
        // Only the category is in no section.
        self::assertCount(1, $crawler->filter('input[name="hidden[]"]'));
        $form = $crawler->selectButton('Save')->form();
        $box = $form['hidden[0]'];
        self::assertInstanceOf(ChoiceFormField::class, $box);
        $box->tick();
        $this->client->submit($form);

        self::assertSame([$this->category], $this->navigation()->hiddenObjects());
    }

    public function testListsEachSectionsItemsAndTheObjectsInNoSection(): void
    {
        $shop = $this->navigation()->createSection('shop', 'Shop');
        $this->navigation()->addItem($shop, NavigationItemKind::Object, $this->product);
        self::signInAsSuperAdmin($this->client);

        $crawler = $this->client->request('GET', '/admin/navigation');

        // The section's label, editable in place, and its item with its kind and machine name.
        self::assertSame('Shop', $crawler->filter('.md-nav-rename input[name="label"]')->attr('value'));
        self::assertSame('Products product (Object)', $crawler->filter('.md-nav-section ol .md-nav-item__label')->text());
        // The objects in no section, under their own heading; "Add section" opens its dialog.
        self::assertSelectorTextSame('#unplaced', 'Objects in no section');
        self::assertSelectorTextContains('.md-nav-section ul .md-nav-item__label', 'Categories');
        self::assertSelectorExists('dialog#add-section form button:contains("Create the section")');
    }

    public function testPutsAnObjectInNoSectionIntoOneFromItsRow(): void
    {
        $shop = $this->navigation()->createSection('shop', 'Shop');
        $this->navigation()->createSection('crm', 'Sales');
        self::signInAsSuperAdmin($this->client);

        $crawler = $this->client->request('GET', '/admin/navigation');
        // Its row's section and button belong to a form of their own, after the hidden boxes'.
        $row = $crawler->filter('#unplaced ~ form li')->reduce(static fn ($li): bool => str_contains($li->text(), 'product'));
        $form = $row->selectButton('Add to section')->form();
        $section = $form['section'];
        self::assertInstanceOf(ChoiceFormField::class, $section);
        $section->select($shop);
        $this->client->submit($form);

        self::assertSame([$this->product], array_map(static fn (NavigationItemDto $item): string => $item->targetId, $this->navigation()->sections()[0]->items));
        $this->client->followRedirect();
        // In a section now, out of the list; a hidden object is offered no section.
        self::assertSelectorTextNotContains('#unplaced ~ form', 'product');
        $this->navigation()->hideObject($this->category, true);
        $crawler = $this->client->request('GET', '/admin/navigation');
        self::assertCount(0, $crawler->filter('#unplaced ~ form button:contains("Add to section")'));
        // The bar over the list, shown by its controller.
        self::assertSelectorExists('[data-controller="check-list"] .md-check-tools[hidden] button:contains("Select all")');
    }

    public function testARefusalIsShownAndChangesNothing(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/admin/navigation');

        $this->client->submitForm('Create the section', ['name' => 'Shop!', 'label' => 'Shop']);
        $this->client->followRedirect();

        self::assertSelectorTextContains('body', 'Lowercase letters and digits');
        self::assertSame([], $this->navigation()->sections());
    }

    public function testOnlyAnAdministratorOfTheModel(): void
    {
        self::signIn($this->client, 'bruno@example.com', [Permissions::record('product', RecordAction::Read)]);

        $this->client->request('GET', '/admin/navigation');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/navigation', ['action' => 'create_section', 'name' => 'shop', 'label' => 'Shop']);
        self::assertResponseStatusCodeSame(403);
    }

    private function navigation(): WorkspaceNavigationInterface
    {
        return self::getContainer()->get(WorkspaceNavigationInterface::class);
    }
}
