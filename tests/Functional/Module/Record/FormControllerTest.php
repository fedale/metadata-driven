<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Record;

use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Application\Command\CreateFieldCommand;
use App\Module\Metadata\Application\Command\CreateObjectCommand;
use App\Module\Metadata\Application\Handler\CreateFieldHandler;
use App\Module\Metadata\Application\Handler\CreateObjectHandler;
use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\FormNodeInput;
use App\Module\Record\Contract\FormRecordManagerInterface;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Tests\Support\CreatesRegistrationForm;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The registration form driven through HTTP, as a browser would: the rows added
 * with "+" are posted with keys of their own, the rows removed are not posted.
 */
final class FormControllerTest extends WebTestCase
{
    use CreatesRegistrationForm;
    use SignsIn;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::createRegistrationForm(self::getContainer());
    }

    public function testRegistersAnAccountWithItsProfileAndPhones(): void
    {
        self::signInAsSuperAdmin($this->client);
        $crawler = $this->client->request('GET', '/f/registration/new');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'User registration');
        // The root's fields, then each section of the root: numbered cards, listed in the index.
        self::assertSame(['Account', 'Profile', 'Qualifications'], $crawler->filter('.md-card__title')->each(static fn ($title): string => $title->text()));
        self::assertSame(['01', '02', '03'], $crawler->filter('.md-index__number')->each(static fn ($number): string => $number->text()));
        self::assertSame('#part-profile', $crawler->filter('.md-index__item')->eq(1)->attr('href'));
        self::assertSelectorTextContains('#part-profile #section-form_sections_profile_sections_phones legend', 'Phones');
        // Phones need one row: it is there, with the defaults of its fields.
        self::assertSame('+39', $crawler->filter('select[name="form[sections][profile][sections][phones][0][values][prefix]"] option[selected]')->attr('value'));
        self::assertStringContainsString('__phones__', (string) $crawler->filter('[data-gridview-collection-prototype-name-value="__phones__"]')->attr('data-gridview-collection-prototype-value'));
        // "inline: true": prefix, number and type on one line.
        self::assertCount(3, $crawler->filter('.gv-collection__row--inline [name^="form[sections][profile][sections][phones][0][values]"]'));
        // An inline row shows its labels as placeholders, the required ones marked.
        self::assertSame('Number *', $crawler->filter('input[name="form[sections][profile][sections][phones][0][values][number]"]')->attr('placeholder'));
        // The city is required by the form only: marked all the same.
        self::assertStringContainsString('required', (string) $crawler->filter('label[for="form_sections_profile_values_city"]')->attr('class'));
        self::assertStringNotContainsString('required', (string) $crawler->filter('label[for="form_sections_profile_values_zipcode"]')->attr('class'));
        self::assertCount(0, $crawler->filter('[name^="form[sections][qualifications]"]'));
        // A new account needs its password: required, without the "keep it" help.
        self::assertSame('required', $crawler->filter('input[name="form[values][password][first]"]')->attr('required'));
        self::assertSelectorTextNotContains('main form', 'Leave empty to keep the current password.');

        $this->client->request('POST', '/f/registration/new', array_replace_recursive($this->values($crawler), ['form' => [
            'values' => ['username' => 'mario', 'email' => 'mario@example.com', 'firstname' => 'Mario', 'lastname' => 'Rossi', 'password' => ['first' => 'secret123', 'second' => 'secret123'], 'active' => '1'],
            'service' => ['terms' => '1'],
            'sections' => [
                'profile' => [
                    'values' => ['gender' => 'f', 'city' => 'Milano', 'zipcode' => '20121'],
                    // The first phone row, plus one added with "+" under a key of its own.
                    'sections' => ['phones' => [
                        0 => ['id' => '', 'values' => ['prefix' => '+39', 'number' => '333 123 4567', 'type' => 'mobile']],
                        3 => ['id' => '', 'values' => ['prefix' => '+41', 'number' => '044 123 45 67', 'type' => 'office']],
                    ]],
                ],
                'qualifications' => [1 => ['id' => '', 'values' => ['title' => 'Computer engineering', 'year' => '2019']]],
            ],
        ]]));

        $account = self::getContainer()->get(RecordFinderInterface::class)->latest('account', 1)[0] ?? null;
        self::assertNotNull($account);
        self::assertResponseRedirects('/f/registration/'.$account->id.'/edit', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'User registration saved.');
        self::assertSame('Milano', $crawler->filter('input[name="form[sections][profile][values][city]"]')->attr('value'));
        self::assertSame(['333 123 4567', '044 123 45 67'], $this->numbers($crawler));
        self::assertSame('Computer engineering', $crawler->filter('input[name="form[sections][qualifications][0][values][title]"]')->attr('value'));

        // Remove the office phone ("Remove" drops its inputs); the password left empty is kept.
        $form = $crawler->selectButton('Save')->form();
        foreach (array_keys($form->all()) as $name) {
            if (str_starts_with($name, 'form[sections][profile][sections][phones][1]')) {
                $form->remove($name);
            }
        }
        $form->setValues(['form[service][terms]' => '1']);
        $this->client->submit($form);
        self::assertResponseRedirects();
        self::assertSame(['333 123 4567'], $this->numbers($this->client->followRedirect()));
    }

    /**
     * Phase 2 of docs/internal/field-permissions-plan.md: a field the user may not read has no
     * control, one they may not write a disabled one, its value not posted; the form's own
     * requirement (the city) does not ask it of them.
     */
    public function testLeavesOutWhatTheUserMayNotReadAndDisablesWhatTheyMayNotWrite(): void
    {
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->restrictField('profile', 'city', FieldRestriction::Write);
        $metadata->restrictField('profile', 'zipcode', FieldRestriction::Read);
        $metadata->restrictField('phone', 'type', FieldRestriction::Write);
        $permissions = [];
        foreach (['account', 'profile', 'phone', 'qualification'] as $object) {
            foreach (RecordAction::cases() as $action) {
                $permissions[] = Permissions::record($object, $action);
            }
        }
        self::signIn($this->client, 'clerk@example.com', $permissions);

        $crawler = $this->client->request('GET', '/f/registration/new');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[name="form[sections][profile][values][zipcode]"]'));
        self::assertSame('disabled', $crawler->filter('input[name="form[sections][profile][values][city]"]')->attr('disabled'));
        self::assertSame('disabled', $crawler->filter('select[name="form[sections][profile][sections][phones][0][values][type]"]')->attr('disabled'));

        $this->client->request('POST', '/f/registration/new', array_replace_recursive($this->values($crawler), ['form' => [
            'values' => ['username' => 'mario', 'email' => 'mario@example.com', 'firstname' => 'Mario', 'lastname' => 'Rossi', 'password' => ['first' => 'secret123', 'second' => 'secret123'], 'active' => '1'],
            'service' => ['terms' => '1'],
            'sections' => ['profile' => [
                'values' => ['gender' => 'f'],
                'sections' => ['phones' => [0 => ['id' => '', 'values' => ['prefix' => '+39', 'number' => '333 123 4567']]]],
            ]],
        ]]));
        self::assertResponseRedirects();

        self::getContainer()->get('security.token_storage')->setToken(null);
        $finder = self::getContainer()->get(RecordFinderInterface::class);
        $phone = $finder->latest('phone', 1)[0] ?? self::fail('No phone saved.');
        self::assertSame('mobile', $phone->get('type'), 'Its default: the control is not submitted.');
        self::assertNull(($finder->latest('profile', 1)[0] ?? self::fail('No profile saved.'))->get('city'));
    }

    public function testLaysEveryNodeOutWithItsLayout(): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->saveForm('registration', <<<'YAML'
            label: User registration
            object: account
            fields: [username, email, firstname, lastname, password, active]
            service_fields:
              - { name: terms, type: boolean, label: I accept the terms, required: true }
            layout: |
              <div class="md-columns">
                <fieldset><legend>Sign-in</legend>{username} {email} {terms}</fieldset>
                <div>{firstname}</div>
              </div>
            sections:
              - name: profile
                label: Profile
                object: profile
                via: account
                layout: '<p class="md-muted">Where you live</p>{city} {zipcode}'
                sections:
                  - { name: phones, label: Phones, object: phone, via: profile, mode: many, min: 1, inline: true }
              - { name: qualifications, label: Qualifications, object: qualification, via: account, mode: many, layout: '<div class="md-columns">{title} {year}</div>' }
            YAML);
        self::signInAsSuperAdmin($this->client);

        $crawler = $this->client->request('GET', '/f/registration/new');
        self::assertResponseIsSuccessful();
        $layout = $crawler->filter('#part-root > .md-view-layout');
        self::assertCount(1, $layout->filter('.md-columns > fieldset [name="form[values][username]"]'));
        self::assertCount(1, $layout->filter('.md-columns > fieldset [name="form[service][terms]"]'));
        self::assertCount(1, $layout->filter('.md-columns > div [name="form[values][firstname]"]'));
        // A section of the root is a card of its own, with its own layout inside it.
        self::assertCount(1, $crawler->filter('#part-profile > .md-view-layout [name="form[sections][profile][values][city]"]'));
        self::assertSelectorTextContains('#part-profile .md-muted', 'Where you live');
        // What a layout leaves out follows it: the account's last name, the profile's gender
        // and phones.
        self::assertCount(0, $layout->filter('[name="form[values][lastname]"]'));
        self::assertCount(1, $crawler->filter('#part-root [name="form[values][lastname]"]'));
        self::assertCount(1, $crawler->filter('#part-profile #form_sections_profile_values_gender'));
        self::assertCount(1, $crawler->filter('#part-profile [name="form[sections][profile][sections][phones][0][values][number]"]'));
        self::assertCount(1, $crawler->filter('#part-qualifications .gv-collection'));
        // Each row of a section follows the section's layout, the rows added with "+" too.
        $prototype = (string) $crawler->filter('[data-gridview-collection-prototype-name-value="__qualifications__"]')->attr('data-gridview-collection-prototype-value');
        self::assertMatchesRegularExpression('/class="md-columns">.*name="form\[sections\]\[qualifications\]\[__qualifications__\]\[values\]\[title\]"/s', $prototype);

        // The names of the inputs do not change: the form saves as before.
        $this->client->request('POST', '/f/registration/new', array_replace_recursive($this->values($crawler), ['form' => [
            'values' => ['username' => 'mario', 'email' => 'mario@example.com', 'firstname' => 'Mario', 'lastname' => 'Rossi', 'password' => ['first' => 'secret123', 'second' => 'secret123']],
            'service' => ['terms' => '1'],
            'sections' => ['profile' => [
                'values' => ['city' => 'Milano'],
                'sections' => ['phones' => [0 => ['id' => '', 'values' => ['prefix' => '+39', 'number' => '333 123 4567', 'type' => 'mobile']]]],
            ]],
        ]]));
        self::assertResponseRedirects();
    }

    public function testAServiceFieldAskedAtCreationOnlyIsLeftOutOfTheEdit(): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->saveForm('registration', str_replace(
            ['required: true }', '{ name: qualifications, label: Qualifications, object: qualification, via: account, mode: many }'],
            ['required: true, ask: create }', '{ name: qualifications, label: Qualifications, object: qualification, via: account, mode: many, service_fields: [{ name: earned, type: boolean, label: I earned it, ask: create }] }'],
            self::REGISTRATION_FORM,
        ));
        self::signInAsSuperAdmin($this->client);
        $crawler = $this->client->request('GET', '/f/registration/new');
        self::assertCount(1, $crawler->filter('[name="form[service][terms]"]'));

        $this->client->request('POST', '/f/registration/new', array_replace_recursive($this->values($crawler), ['form' => [
            'values' => ['username' => 'mario', 'email' => 'mario@example.com', 'firstname' => 'Mario', 'lastname' => 'Rossi', 'password' => ['first' => 'secret123', 'second' => 'secret123']],
            'service' => ['terms' => '1'],
            'sections' => [
                'profile' => ['values' => ['city' => 'Milano'], 'sections' => ['phones' => [0 => ['id' => '', 'values' => ['prefix' => '+39', 'number' => '333 123 4567', 'type' => 'mobile']]]]],
                'qualifications' => [0 => ['id' => '', 'values' => ['title' => 'Computer engineering', 'year' => '2019']]],
            ],
        ]]));
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();

        // The terms are not asked again, nor is "earned" on the saved row; a row added with "+"
        // is new, and asks it.
        self::assertCount(0, $crawler->filter('[name="form[service][terms]"]'));
        self::assertCount(0, $crawler->filter('[name="form[sections][qualifications][0][service][earned]"]'));
        self::assertStringContainsString('[__qualifications__][service][earned]', (string) $crawler->filter('[data-gridview-collection-prototype-name-value="__qualifications__"]')->attr('data-gridview-collection-prototype-value'));

        $this->client->submit($crawler->selectButton('Save')->form());
        self::assertResponseRedirects();
    }

    public function testSaveAndNewSavesThenOpensAnEmptyForm(): void
    {
        self::signInAsSuperAdmin($this->client);
        $crawler = $this->client->request('GET', '/f/registration/new');
        self::assertCount(2, $crawler->filter('button[name="_action"][value="save_new"]'));

        $this->client->request('POST', '/f/registration/new', array_replace_recursive($this->values($crawler), ['_action' => 'save_new', 'form' => [
            'values' => ['username' => 'mario', 'email' => 'mario@example.com', 'firstname' => 'Mario', 'lastname' => 'Rossi', 'password' => ['first' => 'secret123', 'second' => 'secret123']],
            'service' => ['terms' => '1'],
            'sections' => ['profile' => [
                'values' => ['city' => 'Milano'],
                'sections' => ['phones' => [0 => ['id' => '', 'values' => ['prefix' => '+39', 'number' => '333 123 4567', 'type' => 'mobile']]]],
            ]],
        ]]));

        self::assertResponseRedirects('/f/registration/new', 303);
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'User registration saved.');
        self::assertSame('', (string) $crawler->filter('input[name="form[values][username]"]')->attr('value'));
        self::assertCount(1, self::getContainer()->get(RecordFinderInterface::class)->latest('account', 1));

        // The edit page of the saved record does not offer it.
        $account = self::getContainer()->get(RecordFinderInterface::class)->latest('account', 1)[0];
        $crawler = $this->client->request('GET', '/f/registration/'.$account->id.'/edit');
        self::assertCount(0, $crawler->filter('button[value="save_new"]'));
    }

    public function testShowsTheErrorsOnTheNestedInputs(): void
    {
        self::signInAsSuperAdmin($this->client);
        $form = $this->client->request('GET', '/f/registration/new')->selectButton('Save')->form([
            'form[values][username]' => 'mario',
            'form[sections][profile][values][zipcode]' => '123',
            'form[sections][profile][sections][phones][0][values][number]' => 'call me',
        ]);

        $crawler = $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('This value is required.', $this->errorsOf($crawler, 'form[values][email]'));
        self::assertStringContainsString('This box must be checked.', $crawler->filter('main form')->text());
        self::assertStringContainsString('This value is not valid.', $this->errorsOf($crawler, 'form[sections][profile][values][zipcode]'));
        self::assertStringContainsString('not a valid phone number', $this->errorsOf($crawler, 'form[sections][profile][sections][phones][0][values][number]'));
        self::assertSame([], self::getContainer()->get(RecordFinderInterface::class)->latest('account'));
    }

    public function testAddButtonsNameTheObjectOfARow(): void
    {
        self::signInAsSuperAdmin($this->client);
        $crawler = $this->client->request('GET', '/f/registration/new');

        self::assertSame(['+ Phone', '+ Qualification'], $crawler->filter('.gv-collection__add')->each(static fn ($button): string => trim($button->text())));
        // A row is one record: named the same way.
        $prototype = (string) $crawler->filter('[data-gridview-collection-prototype-name-value="__qualifications__"]')->attr('data-gridview-collection-prototype-value');
        self::assertStringContainsString('<span class="md-row__title">Qualification</span>', $prototype);
    }

    public function testAnAdministratorMayShowTheMachineNames(): void
    {
        self::signInAsSuperAdmin($this->client);
        $crawler = $this->client->request('GET', '/f/registration/new');

        self::assertSame('machine-names', $crawler->filter('form#form-sheet')->attr('data-controller'));
        self::assertSame('false', $crawler->filter('.md-sheet__machine-names')->attr('aria-pressed'));
        // The names the controller shows: those of the rows, service fields included.
        self::assertCount(1, $crawler->filter('[data-gv-field="email"]'));
        self::assertCount(1, $crawler->filter('[data-md-name="terms"]'));
        self::assertCount(0, $crawler->filter('[data-gv-field="terms"]'));
    }

    public function testOtherUsersSeeNoMachineNames(): void
    {
        $permissions = [];
        foreach (['account', 'profile', 'phone', 'qualification'] as $object) {
            $permissions[] = \sprintf('record.%s.read', $object);
            $permissions[] = \sprintf('record.%s.create', $object);
        }
        self::signIn($this->client, 'clerk@example.com', $permissions);
        $crawler = $this->client->request('GET', '/f/registration/new');

        self::assertResponseIsSuccessful();
        self::assertNull($crawler->filter('form#form-sheet')->attr('data-controller'));
        self::assertSelectorNotExists('.md-sheet__machine-names');
    }

    public function testNeedsThePermissionsOfEveryObject(): void
    {
        // May create accounts and profiles, but not phones nor qualifications.
        self::signIn($this->client, 'clerk@example.com', ['record.account.read', 'record.account.create', 'record.profile.read', 'record.profile.create']);

        $this->client->request('GET', '/f/registration/new');
        self::assertResponseStatusCodeSame(403);
    }

    public function testRemovingRowsNeedsTheDeletePermissionOfTheirCascades(): void
    {
        // Deleting a phone deletes its calls: an object the form does not show.
        $container = self::getContainer();
        $container->get(CreateObjectHandler::class)(new CreateObjectCommand('call', 'Call', 'Calls'));
        $container->get(CreateFieldHandler::class)(new CreateFieldCommand('call', 'phone', 'relation', 'Phone', settings: ['target' => 'phone', 'onDelete' => 'cascade']));
        $permissions = [];
        foreach (['account', 'profile', 'phone', 'qualification'] as $object) {
            foreach (['read', 'create', 'update', 'delete'] as $action) {
                $permissions[] = \sprintf('record.%s.%s', $object, $action);
            }
        }
        self::signIn($this->client, 'clerk@example.com', [...$permissions, 'record.call.read']);
        $id = $container->get(FormRecordManagerInterface::class)->save('registration', null, new FormNodeInput(
            values: ['username' => 'mario', 'email' => 'mario@example.com', 'firstname' => 'Mario', 'lastname' => 'Rossi', 'password' => 'secret123'],
            service: ['terms' => true],
            sections: ['profile' => new FormNodeInput(values: ['city' => 'Milano'], sections: ['phones' => [new FormNodeInput(values: ['number' => '333 123 4567'])]])],
        ));

        // The page opens read-only; saving it is refused.
        $crawler = $this->client->request('GET', '/f/registration/'.$id.'/edit');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->selectButton('Save'));
        $this->client->request('POST', '/f/registration/'.$id.'/edit', ['form' => []]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAnUnknownFormIsNotFound(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/f/ghost/new');
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return array<mixed> the values the page's form would post
     */
    private function values(Crawler $crawler): array
    {
        return $crawler->selectButton('Save')->form()->getPhpValues();
    }

    /**
     * @return list<string|null> the phone numbers on the page, in order
     */
    private function numbers(Crawler $crawler): array
    {
        return $crawler->filter('input[name$="[values][number]"]')->each(static fn (Crawler $input): ?string => $input->attr('value'));
    }

    private function errorsOf(Crawler $crawler, string $name): string
    {
        // The errors of an input are listed in its row.
        return $crawler->filter('[name="'.$name.'"]')->closest('.gv-form-row')?->text() ?? '';
    }
}
