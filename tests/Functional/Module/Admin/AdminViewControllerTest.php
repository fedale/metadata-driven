<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Admin;

use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Tests\Support\CreatesPetObject;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The page of every view, and the pages opened from it, which come back to it.
 */
final class AdminViewControllerTest extends WebTestCase
{
    use CreatesPetObject;
    use SignsIn;

    private KernelBrowser $client;
    private MetadataManagerInterface $metadata;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::signInAsSuperAdmin($this->client);
        self::createPetObject(self::getContainer());
        $this->metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $this->metadata->createObject('author', 'Author', 'Authors');
        $this->metadata->createField('author', 'name', 'text', 'Name');
        $this->metadata->saveView('pet', ViewKind::Form, 'card', '<fieldset>{name}</fieldset>');
        $this->metadata->saveView('pet', ViewKind::Grid, 'short', 'columns: [name]');
        $this->metadata->saveView('author', ViewKind::Grid, 'names', 'columns: [name]');
    }

    public function testListsTheViewsOfEveryObject(): void
    {
        $crawler = $this->client->request('GET', '/admin/views');
        self::assertResponseIsSuccessful();
        $rows = $crawler->filter('tbody tr');
        self::assertSame(['names Authors Grid', 'card Pets Form', 'short Pets Grid'], $rows->each(
            static fn (Crawler $row): string => implode(' ', \array_slice($row->filter('td')->each(static fn (Crawler $cell): string => trim($cell->text())), 0, 3)),
        ));
        // What the filters of the page look at.
        self::assertSame(['grid', 'form', 'grid'], $rows->extract(['data-kind']));
        self::assertEqualsCanonicalizing(['', 'form', 'grid'], $crawler->filter('select[data-tile-filter-target="kind"] option')->extract(['value']));
        self::assertSame('/o/author/grid/names', self::normalized($rows->eq(0)->selectLink('Open')->attr('href')));
        self::assertSame('/admin/forms/new?from=view:pet.card', self::normalized($rows->eq(1)->selectLink('Create a form')->attr('href')));
    }

    public function testAViewAddedFromTheListAsksItsObjectAndTypeAndComesBack(): void
    {
        $this->client->request('GET', '/admin/views');
        $this->client->clickLink('Add view');
        self::assertSelectorTextSame('.md-side-nav__item--current', 'Views');
        $this->client->submitForm('Continue', ['view_start[kind]' => 'form'], 'GET');
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('.gv-form-error');

        $this->client->submitForm('Continue', ['view_start[object]' => 'author', 'view_start[kind]' => 'form'], 'GET');
        self::assertResponseRedirects('/admin/objects/author/views/new/form?list=1', 303);
        $crawler = $this->client->followRedirect();
        self::assertSame('/admin/views', $crawler->filter('main a:contains("← Views")')->attr('href'));
        // The object chosen stays chosen, to change the type.
        $this->client->clickLink('Change the type');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('option[value="author"][selected]');
        $this->client->back();
        $this->client->submitForm('Save', ['view[name]' => 'main']);
        self::assertResponseRedirects('/admin/views', 303);

        $crawler = $this->client->followRedirect();
        $this->client->click($crawler->selectLink('short')->link());
        $this->client->submitForm('Save');
        self::assertResponseRedirects('/admin/views', 303);
        $crawler = $this->client->followRedirect();
        $this->client->click($crawler->selectLink('short')->link());
        $this->client->submitForm('Delete');
        self::assertResponseRedirects('/admin/views', 303);
        self::assertNull(self::getContainer()->get(MetadataRegistryInterface::class)->getObject('pet')->view(ViewKind::Grid));
    }

    public function testAFormViewIsSavedAndLeadsToAFormCopyingIt(): void
    {
        $this->client->request('GET', '/admin/objects/pet/views/new/grid');
        self::assertSelectorNotExists('button[name="create_form"]');

        $this->client->request('GET', '/admin/objects/author/views/new/form');
        $this->client->submitForm('Save and create a form', ['view[name]' => 'main', 'view[source]' => '<fieldset>{name}</fieldset>']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame('/admin/forms/new?from=view:author.main', self::normalized($this->client->getResponse()->headers->get('Location')));
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('<fieldset>{name}</fieldset>', $crawler->filter('textarea')->text(null, false));

        // Refused: still on the view.
        $this->client->request('GET', '/admin/objects/author/views/new/form');
        $this->client->submitForm('Save and create a form', ['view[name]' => 'other', 'view[source]' => 'nothing placed']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testOnlyAnAdministratorMayOpenThem(): void
    {
        self::signIn($this->client, 'member@example.com');
        foreach (['/admin/views', '/admin/views/new', '/admin/forms/new?from=object:pet'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403, $url);
        }
    }

    private static function normalized(?string $url): string
    {
        return rawurldecode((string) $url);
    }
}
