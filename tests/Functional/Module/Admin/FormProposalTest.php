<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Admin;

use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Tests\Support\CreatesPetObject;
use App\Tests\Support\SignsIn;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * A new form started from an object or from a form view: what is proposed, and that it can be saved as it is.
 */
final class FormProposalTest extends WebTestCase
{
    use CreatesPetObject;
    use SignsIn;

    private const array PET_FIELDS = ['name', 'species', 'weight', 'age', 'vaccinated', 'born_on', 'chip_code', 'owner_email'];

    private KernelBrowser $client;
    private MetadataManagerInterface $metadata;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::signInAsSuperAdmin($this->client);
        self::createPetObject(self::getContainer());
        $this->metadata = self::getContainer()->get(MetadataManagerInterface::class);
    }

    public function testAnObjectStartsAFormWithEveryFieldOfIts(): void
    {
        self::assertSame(['label' => 'Pet', 'object' => 'pet', 'fields' => self::PET_FIELDS], $this->proposed('object:pet'));

        $this->client->submitForm('Save');
        self::assertResponseRedirects('/admin/forms/pet', 303);
        $this->client->request('GET', '/f/pet/new');
        self::assertResponseIsSuccessful();
        // The name is taken now.
        $crawler = $this->client->request('GET', '/admin/forms/new?from=object:pet');
        self::assertSame('pet_2', $crawler->filter('[name="form_definition[name]"]')->attr('value'));
    }

    public function testAViewIsCopiedWithItsLayout(): void
    {
        $layout = "<div class=\"md-columns\">\n    <fieldset>\n        <legend>Who: a &amp; b</legend>\n        {name}\n    </fieldset>\n</div>\n{species}";
        $this->metadata->saveView('pet', ViewKind::Form, 'card', $layout);

        self::assertSame(['label' => 'Pet', 'object' => 'pet', 'layout' => $layout], $this->proposed('view:pet.card'));
        self::assertSelectorExists('option[value="view:pet.card"][selected]');
        // Written as one would: a line of HTML on each line.
        self::assertStringContainsString("layout: |-\n", (string) $this->client->getCrawler()->filter('textarea')->text(null, false));
        $this->client->submitForm('Save');
        self::assertResponseRedirects('/admin/forms/pet', 303);

        // A copy: the view goes its own way.
        $this->metadata->saveView('pet', ViewKind::Form, 'card', '{name}');
        self::assertSame($layout, self::getContainer()->get(MetadataRegistryInterface::class)->getForm('pet')->root->layout);
        $this->client->request('GET', '/f/pet/new');
        self::assertSelectorTextContains('fieldset legend', 'Who: a & b');
    }

    public function testAViewPlacingASystemFieldNamesTheFields(): void
    {
        $this->metadata->saveView('pet', ViewKind::Form, 'card', '{name} {active}');

        self::assertSame(['label' => 'Pet', 'object' => 'pet', 'fields' => [...self::PET_FIELDS, 'active'], 'layout' => '{name} {active}'], $this->proposed('view:pet.card'));
        $this->client->submitForm('Save');
        self::assertResponseRedirects('/admin/forms/pet', 303);
    }

    public function testWithNothingChosenTheExampleIsThere(): void
    {
        $this->metadata->saveView('pet', ViewKind::Grid, 'short', 'columns: [name]');
        $crawler = $this->client->request('GET', '/admin/forms/new');
        self::assertStringContainsString('object: account', $crawler->filter('textarea')->text(null, false));
        // The objects, and the form views only.
        self::assertSame(['', 'object:pet'], $crawler->filter('#form-from option')->extract(['value']));
    }

    #[DataProvider('unknown')]
    public function testThereIsNothingToStartFrom(string $from): void
    {
        $this->metadata->saveView('pet', ViewKind::Grid, 'short', 'columns: [name]');
        $this->client->request('GET', '/admin/forms/new', ['from' => $from]);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function unknown(): iterable
    {
        yield ['object:nothing'];
        yield ['object:pet.short'];
        yield ['view:pet'];
        yield ['view:pet.nothing'];
        yield 'a grid view' => ['view:pet.short'];
        yield ['form:pet'];
        yield ['pet'];
    }

    private function proposed(string $from): mixed
    {
        $crawler = $this->client->request('GET', '/admin/forms/new', ['from' => $from]);
        self::assertResponseIsSuccessful();
        self::assertSame('pet', $crawler->filter('[name="form_definition[name]"]')->attr('value'));

        return Yaml::parse($crawler->filter('textarea')->text(null, false));
    }
}
