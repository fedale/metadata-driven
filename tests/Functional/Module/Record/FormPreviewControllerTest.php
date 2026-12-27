<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Record;

use App\Module\Access\Contract\Permissions;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Tests\Support\CreatesRegistrationForm;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The preview of a form being written, in the Preview tab of its editor.
 */
final class FormPreviewControllerTest extends WebTestCase
{
    use CreatesRegistrationForm;
    use SignsIn;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::signInAsSuperAdmin($this->client);
        self::createRegistrationForm(self::getContainer());
    }

    public function testShowsTheFormAsWrittenAndSavesNothing(): void
    {
        $this->manager()->translate('en', 'text.address', 'Where one lives');
        $forms = array_keys($this->registry()->allForms());
        $this->preview(<<<'YAML'
            label: Phone book
            object: profile
            fields: [city, zipcode]
            layout: '<fieldset><legend>{t:address}</legend>{city}</fieldset>'
            sections:
              - { name: phones, label: Its phones, object: phone, via: profile, mode: many }
            YAML);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Phone book');
        self::assertSame(['Profile', 'Its phones'], $this->client->getCrawler()->filter('.md-card__title')->each(static fn ($title): string => $title->text()));
        // The texts of the layout, and what it leaves out after it.
        self::assertSelectorTextSame('legend', 'Where one lives');
        self::assertSelectorExists('[name="form[values][zipcode]"]');
        // A row, though none is asked.
        self::assertSelectorExists('[name^="form[sections][phones][0][values]"]');

        // Nothing to fill in, to submit, nor to leave to.
        self::assertSelectorNotExists('input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled])');
        self::assertSelectorNotExists('button[type="submit"]');
        self::assertSelectorNotExists('a[href^="/"]');
        self::assertSelectorNotExists('.md-topbar');
        self::assertSame($forms, array_keys($this->registry()->allForms()));
    }

    public function testTheSavedDefinitionAndEveryObjectOfItCanBeShown(): void
    {
        $this->preview($this->registry()->getForm('registration')->source);
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(3, '.md-card');
    }

    public function testTellsEveryErrorInstead(): void
    {
        $this->preview("label: A\nobject: profile\nfields: [nothing]\nsections:\n  - { name: notes, object: note }");
        self::assertResponseStatusCodeSame(422);
        self::assertGreaterThan(1, $this->client->getCrawler()->filter('.md-visual__problems li')->count());
        self::assertSelectorNotExists('form');

        foreach (['label: [', ''] as $broken) {
            $this->preview($broken);
            self::assertResponseStatusCodeSame(422);
            self::assertSelectorExists('.md-visual__problems li');
        }
    }

    public function testIsForAdministratorsOnly(): void
    {
        self::signIn($this->client, 'member@example.com');
        $this->preview("label: A\nobject: profile");
        self::assertResponseStatusCodeSame(403);

        // The definition says nothing of the records: administering is enough.
        self::signIn($this->client, 'builder@example.com', [Permissions::ADMINISTER]);
        $this->preview("label: A\nobject: profile");
        self::assertResponseIsSuccessful();
    }

    private function preview(string $definition): void
    {
        $this->client->request('POST', '/admin/form-preview', ['definition' => $definition]);
    }

    private function registry(): MetadataRegistryInterface
    {
        return self::getContainer()->get(MetadataRegistryInterface::class);
    }

    private function manager(): MetadataManagerInterface
    {
        return self::getContainer()->get(MetadataManagerInterface::class);
    }
}
