<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Admin;

use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Tests\Support\CreatesRegistrationForm;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Forms written and checked from the admin UI.
 */
final class AdminFormControllerTest extends WebTestCase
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

    public function testWritesAFormAndShowsEveryErrorOfItsDefinition(): void
    {
        $crawler = $this->client->request('GET', '/admin/forms');
        self::assertSelectorTextContains('table', 'User registration');
        $this->client->click($crawler->selectLink('Add form')->link());
        // A new form: every object is among the others, each with where its relations point.
        self::assertAnySelectorTextContains('.md-form-object__relation', 'via profile → profile');
        // Its preview is of what is written, so a new form has one too.
        self::assertSelectorExists('iframe[data-draft="/admin/form-preview"]');
        self::assertSelectorNotExists('.md-danger-zone');

        $this->client->submitForm('Save', [
            'form_definition[name]' => 'phonebook',
            'form_definition[definition]' => "label: Phone book\nobject: profile\nsections:\n  - { name: phones, label: Phones, object: phone, via: account, mode: many }\n  - { name: notes, object: note }",
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertAnySelectorTextContains('.gv-form-error', 'phones: "account" is not a relation field of "phone" pointing at "profile" (candidates: profile).');
        self::assertAnySelectorTextContains('.gv-form-error', 'notes: "label" must be a text');
        self::assertFalse($this->registry()->hasForm('phonebook'));

        $this->client->submitForm('Save', [
            'form_definition[name]' => 'phonebook',
            'form_definition[definition]' => "label: Phone book\nobject: profile\nfields: [city]\nsections:\n  - { name: phones, label: Phones, object: phone, via: profile, mode: many }",
        ]);
        self::assertResponseRedirects('/admin/forms/phonebook', 303);
        self::assertSame(['profile', 'phone'], $this->registry()->getForm('phonebook')->root->objects());

        $this->client->followRedirect();
        $this->client->submitForm('Delete form');
        self::assertResponseRedirects('/admin/forms', 303);
        self::assertFalse($this->registry()->hasForm('phonebook'));
    }

    public function testTheEditorShowsTheStructureAndTheObjectsOfTheSavedForm(): void
    {
        $crawler = $this->client->request('GET', '/admin/forms/registration');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'User registration');
        self::assertSelectorTextContains('.md-form-editor__meta', 'Object account · 3 sections');
        self::assertSelectorExists('a[href="/f/registration/new"]');
        // The Save of the header submits the definition's form, by its id.
        self::assertSame('form-definition', $crawler->selectButton('Save')->attr('form'));
        self::assertSame('/admin/form-preview', $crawler->filter('iframe')->attr('data-draft'));
        self::assertSame('form-definition', $crawler->filter('form[name="form_definition"]')->attr('id'));

        // The tree of the saved definition, depth first.
        $nodes = $crawler->filter('.md-form-structure__node');
        self::assertCount(4, $nodes);
        self::assertSame(
            ['User registration', 'Profile', 'Phones many', 'Qualifications many'],
            $nodes->filter('.md-form-structure__label')->each(static fn ($label): string => $label->text()),
        );
        self::assertStringContainsString('account · 6 fields (+1 service)', $nodes->eq(0)->text());
        self::assertStringContainsString('phone · via profile', $nodes->eq(2)->text());
        self::assertStringContainsString('min 1', $nodes->eq(2)->text());
        self::assertSame('--depth: 2', $nodes->eq(2)->attr('style'));

        // The objects of the form first, in its order, each pointing at its parent's object.
        $groups = $crawler->filter('.md-form-objects__group');
        self::assertSame('In this form', $groups->eq(0)->filter('h3')->text());
        self::assertSame(['account', 'profile', 'phone', 'qualification'], $groups->eq(0)->filter('summary code')->each(static fn ($code): string => $code->text()));
        self::assertStringContainsString('→ profile', $groups->eq(0)->filter('summary')->eq(2)->text());
        // The fields the form shows are marked among those of the object: not the one it is linked by.
        self::assertSame(['gender', 'birthdate', 'city', 'zipcode'], $groups->eq(0)->filter('.md-form-object')->eq(1)->filter('.md-chip--used')->each(static fn ($chip): string => $chip->text()));

        self::assertSelectorTextContains('.md-danger-zone', 'Records already saved stay.');
    }

    public function testDeletingAFormNeedsAValidToken(): void
    {
        // A cross-site request: no form token, and an origin the stateless CSRF check refuses.
        $this->client->setServerParameter('HTTP_ORIGIN', 'https://evil.example');
        $this->client->request('POST', '/admin/forms/registration/delete', ['delete_form' => []]);
        self::assertTrue($this->registry()->hasForm('registration'));
    }

    public function testTheFormsPageOfRecordsOffersTheForms(): void
    {
        $this->client->request('GET', '/forms');
        self::assertSelectorTextContains('main', 'User registration');
    }

    private function registry(): MetadataRegistryInterface
    {
        return self::getContainer()->get(MetadataRegistryInterface::class);
    }
}
