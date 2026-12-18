<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Admin;

use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\ObjectGroupsInterface;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * /admin/objects/groups: the groups of objects made, filled, emptied and deleted, under Objects
 * in the sidebar.
 */
final class AdminObjectGroupControllerTest extends WebTestCase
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

    public function testBuildsAGroup(): void
    {
        self::signInAsSuperAdmin($this->client);

        $this->client->request('GET', '/admin/objects/groups');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Create the group', ['name' => 'shop', 'label' => 'Shop']);
        $this->client->followRedirect();
        $this->client->submitForm('Add', ['object' => $this->category]);
        $this->client->followRedirect();
        $this->client->submitForm('Add', ['object' => $this->product]);
        $this->client->followRedirect();
        $this->client->submitForm('Rename', ['label' => 'Store']);
        $crawler = $this->client->followRedirect();

        $groups = $this->objectGroups()->groups();
        self::assertSame([['shop', 'Store']], array_map(static fn ($group): array => [$group->name, $group->label], $groups));
        self::assertEqualsCanonicalizing([$this->product, $this->category], $groups[0]->objectIds);
        // Everything is in it: nothing left to add.
        self::assertCount(0, $crawler->filter('select[name="object"]'));

        $this->client->submit($crawler->filter('.md-nav-items li')->first()->selectButton('Take out')->form());
        $crawler = $this->client->followRedirect();
        self::assertCount(1, $this->objectGroups()->groups()[0]->objectIds);
        $this->client->submit($crawler->selectButton('Delete the group')->form());
        self::assertSame([], $this->objectGroups()->groups());
    }

    public function testIsTheGroupsEntryUnderObjects(): void
    {
        $shop = $this->objectGroups()->createGroup('shop', 'Shop');
        $this->objectGroups()->addObject($shop, $this->product);
        self::signInAsSuperAdmin($this->client);

        $crawler = $this->client->request('GET', '/admin/objects/groups');

        self::assertSame('Shop', $crawler->filter('.md-nav-rename input[name="label"]')->attr('value'));
        self::assertSame('Products product', $crawler->filter('.md-nav-items .md-nav-item__label')->text());
        self::assertSelectorTextSame('.md-side-nav__child--current', 'Groups');
        // The objects' own list is the entry's other page, current on /admin.
        $this->client->request('GET', '/admin/objects/list');
        self::assertSelectorTextSame('.md-side-nav__child--current', 'List');
    }

    public function testARefusalIsShownAndChangesNothing(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/admin/objects/groups');

        $this->client->submitForm('Create the group', ['name' => 'Shop!', 'label' => 'Shop']);
        $this->client->followRedirect();

        self::assertSelectorTextContains('body', 'Lowercase letters and digits');
        self::assertSame([], $this->objectGroups()->groups());
    }

    public function testOnlyAnAdministratorOfTheModel(): void
    {
        self::signIn($this->client, 'bruno@example.com', [Permissions::record('product', RecordAction::Read)]);

        $this->client->request('GET', '/admin/objects/groups');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/objects/groups', ['action' => 'create_group', 'name' => 'shop', 'label' => 'Shop']);
        self::assertResponseStatusCodeSame(403);
    }

    private function objectGroups(): ObjectGroupsInterface
    {
        return self::getContainer()->get(ObjectGroupsInterface::class);
    }
}
