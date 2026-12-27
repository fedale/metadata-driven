<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Record;

use App\Module\Metadata\Contract\Dto\FieldRestriction;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Record\Contract\Dto\FormNodeInput;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\FormRecordManagerInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Tests\Support\CreatesRegistrationForm;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The view of a form (/f/<form>/<id>): the records a form writes, with their values and nothing
 * to fill in.
 */
final class FormViewTest extends WebTestCase
{
    use CreatesRegistrationForm;
    use SignsIn;

    private const array READ = ['record.account.read', 'record.profile.read', 'record.phone.read', 'record.qualification.read'];

    private KernelBrowser $client;
    private string $id;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        self::createRegistrationForm(self::getContainer());
        $this->id = self::getContainer()->get(FormRecordManagerInterface::class)->save('registration', null, new FormNodeInput(
            values: ['username' => 'mario', 'email' => 'mario@example.com', 'firstname' => 'Mario', 'lastname' => '<b>Rossi</b>', 'password' => 'secret123', 'active' => true],
            service: ['terms' => true],
            sections: ['profile' => new FormNodeInput(values: ['gender' => 'f', 'city' => 'Milano'], sections: ['phones' => [
                new FormNodeInput(values: ['prefix' => '+39', 'number' => '333 123 4567', 'type' => 'mobile']),
                new FormNodeInput(values: ['prefix' => '+41', 'number' => '044 123 45 67', 'type' => 'office']),
            ]])],
        ));
    }

    public function testShowsTheRecordAndThoseOfItsSections(): void
    {
        self::signInAsSuperAdmin($this->client);

        $crawler = $this->client->request('GET', '/f/registration/'.$this->id);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'User registration');
        self::assertSame(['Account', 'Profile', 'Qualifications'], $crawler->filter('.md-card__title')->each(static fn (Crawler $title): string => $title->text()));
        // Neither the password nor the service field (the terms); a value is escaped.
        self::assertSame(
            ['username' => 'mario', 'email' => 'mario@example.com', 'firstname' => 'Mario', 'lastname' => '<b>Rossi</b>', 'active' => '✓'],
            self::values($crawler->filter('#part-root')),
        );
        self::assertSame('mailto:mario@example.com', $crawler->filter('[data-field=email] a')->attr('href'));
        // An option by its label, an empty value as a dash.
        $profile = self::values($crawler->filter('#part-profile'));
        self::assertSame(['Female', 'Milano', '—'], [$profile['gender'], $profile['city'], $profile['birthdate']]);
        self::assertSame(['333 123 4567', '044 123 45 67'], $crawler->filter('#part-profile [data-field=number] dd')->each(static fn (Crawler $value): string => $value->text()));
        self::assertSelectorTextContains('#part-qualifications', 'No entries');
        // Nothing to fill in; Edit leads to the form.
        self::assertCount(0, $crawler->filter('.md-sheet input, .md-sheet select, .md-sheet textarea'));
        self::assertSame('/f/registration/'.$this->id.'/edit', $crawler->selectLink('Edit')->attr('href'));
    }

    public function testPlacesTheValuesWithTheLayout(): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->saveForm('registration', <<<'YAML'
            label: User registration
            object: account
            service_fields:
              - { name: terms, type: boolean, label: I accept the terms }
            layout: '<div class="md-columns"><fieldset><legend>Sign-in</legend>{username} {password} {terms}</fieldset></div>'
            sections:
              - name: profile
                label: Profile
                object: profile
                via: account
                layout: '<div class="where">{city} {phones}</div>'
                sections:
                  - { name: phones, label: Phones, object: phone, via: profile, mode: many }
            YAML);
        self::signInAsSuperAdmin($this->client);

        $crawler = $this->client->request('GET', '/f/registration/'.$this->id);

        self::assertResponseIsSuccessful();
        self::assertSame(['username' => 'mario'], self::values($crawler->filter('#part-root .md-columns > fieldset')));
        // What the layout leaves out follows it, once.
        self::assertCount(1, $crawler->filter('#part-root [data-field=lastname]'));
        self::assertCount(0, $crawler->filter('#part-root .md-view-layout [data-field=lastname]'));
        self::assertCount(1, $crawler->filter('#part-profile .where [data-field=city]'));
        self::assertCount(2, $crawler->filter('#part-profile [data-field=number]'));
        self::assertCount(2, $crawler->filter('#part-profile .where [data-field=number]'));
        self::assertStringNotContainsString('{', $crawler->filter('.md-sheet')->text());
    }

    public function testShowsOnlyWhatTheUserMayRead(): void
    {
        self::getContainer()->get(MetadataManagerInterface::class)->restrictField('profile', 'city', FieldRestriction::Read);
        self::signIn($this->client, 'reader@example.com', self::READ);

        $crawler = $this->client->request('GET', '/f/registration/'.$this->id);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-field=city]'));
        self::assertStringNotContainsString('Milano', $crawler->html());
        self::assertCount(0, $crawler->selectLink('Edit'), 'Saving the form takes more than reading.');
    }

    public function testNeedsToReadEveryObjectOfTheForm(): void
    {
        self::signIn($this->client, 'clerk@example.com', ['record.account.read', 'record.profile.read']);

        $this->client->request('GET', '/f/registration/'.$this->id);
        self::assertResponseStatusCodeSame(403);

        // Nor is it offered on the pages of the object they may read.
        self::assertCount(0, $this->client->request('GET', '/o/account')->filter('a[href="/f/registration/'.$this->id.'"]'));
        self::assertCount(0, $this->client->request('GET', '/o/account/'.$this->id.'/edit')->filter('a[href="/f/registration/'.$this->id.'"]'));
    }

    public function testAnUnknownRecordIsNotFound(): void
    {
        self::signInAsSuperAdmin($this->client);

        $this->client->request('GET', '/f/registration/01890000-0000-7000-8000-000000000000');
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheGridTheRecordAndTheFormLeadToIt(): void
    {
        self::signInAsSuperAdmin($this->client);
        $url = '/f/registration/'.$this->id;

        self::assertSame('View', $this->client->request('GET', '/o/account')->filter('a[href="'.$url.'"]')->text());
        foreach (['/o/account/'.$this->id.'/edit', $url.'/edit'] as $page) {
            self::assertSame('View', $this->client->request('GET', $page)->filter('.md-sheet__actions a[href="'.$url.'"]')->text(), $page);
        }

        // Several forms about the object: each by its name.
        self::getContainer()->get(MetadataManagerInterface::class)->saveForm('card', "label: Card\nobject: account\n");
        $links = $this->client->request('GET', '/o/account')->filter('a[href^="/f/"]')->each(static fn (Crawler $link): string => $link->text());
        sort($links);
        self::assertSame(['Card', 'User registration'], $links);
        self::assertCount(2, $this->client->request('GET', '/o/account/'.$this->id.'/edit')->filter('.md-sheet__actions .md-menu a[href^="/f/"]'));
        // An object no form is about: nothing.
        self::assertCount(0, $this->client->request('GET', '/o/phone')->filter('a[href^="/f/"]'));
    }

    public function testLinksAnAddressAndDrawsLabelsAsBadges(): void
    {
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('site', 'Site', 'Sites');
        $metadata->createField('site', 'address', 'url', 'Address');
        $metadata->createField('site', 'labels', 'tags', 'Labels');
        $metadata->saveForm('site_card', "label: Site card\nobject: site\nfields: [address, labels]\n");
        $id = self::getContainer()->get(RecordManagerInterface::class)->create(new RecordInput('site', ['address' => 'https://example.com/?a=1&b=2', 'labels' => ['Urgent', 'Client']]))->id;
        self::signInAsSuperAdmin($this->client);

        $crawler = $this->client->request('GET', '/f/site_card/'.$id);

        self::assertSame('https://example.com/?a=1&b=2', $crawler->filter('[data-field=address] a')->attr('href'));
        self::assertSame(['Urgent', 'Client'], $crawler->filter('[data-field=labels] .gv-badge')->each(static fn (Crawler $badge): string => $badge->text()));
    }

    /**
     * @return array<string, string> the values shown, by field
     */
    private static function values(Crawler $part): array
    {
        $values = [];
        foreach ($part->filter('.md-value') as $value) {
            $crawler = new Crawler($value);
            $values[(string) $crawler->attr('data-field')] = $crawler->filter('dd')->text();
        }

        return $values;
    }
}
