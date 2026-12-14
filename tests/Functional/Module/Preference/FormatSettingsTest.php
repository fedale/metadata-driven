<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Preference;

use App\Module\Metadata\Application\Command\CreateFieldCommand;
use App\Module\Metadata\Application\Command\CreateObjectCommand;
use App\Module\Metadata\Application\Handler\CreateFieldHandler;
use App\Module\Metadata\Application\Handler\CreateObjectHandler;
use App\Module\Preference\Application\PreferenceSettings;
use App\Module\Preference\Contract\PreferenceLevel;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Tests\Support\SignsIn;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Mime\Email;

/**
 * The formats (time zone, date, time, number, first day of the week) at the three levels, and
 * where they apply: the grids, their date filter, the record forms, the pages, the emails.
 */
final class FormatSettingsTest extends WebTestCase
{
    use SignsIn;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $limits = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $limits);
        $limits->clear();
    }

    public function testTheGridWritesMomentsInTheTimeZoneAndFiltersTheUsersDays(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->createEvents();
        $this->settings()->save(PreferenceLevel::Workspace, [
            'timezone' => 'Europe/Rome',
            'date_format' => 'iso',
            'time_format' => '24h',
            'number_format' => 'dot_comma',
            'week_start' => 'saturday',
        ]);

        $crawler = $this->client->request('GET', '/o/event', ['sort' => 'name']);
        self::assertResponseIsSuccessful();
        // 23:30 UTC on the 12th is 00:30 on the 13th in Rome; a day stays the day it is.
        self::assertSame(['2026-03-13 00:30', '2026-03-12 11:00'], $this->cells('starts_at'));
        self::assertSame(['2026-03-12', '2026-03-12'], $this->cells('day'));
        self::assertSame(['1.234,50', '7,00'], $this->cells('price'));
        // The filter's calendar in the date format, from the first day of the week chosen.
        $options = json_decode((string) $crawler->filter('[data-gridview-date-filter-options-value]')->first()->attr('data-gridview-date-filter-options-value'), true);
        self::assertIsArray($options);
        self::assertSame('Y-m-d', $options['altFormat']);
        self::assertSame(6, $options['firstDayOfWeek']);

        // The 13th, in Rome: the late one, which is the 12th in UTC.
        $this->client->request('GET', '/o/event', ['sort' => 'name', 'fedaleForm' => ['starts_at' => ['from' => '2026-03-13', 'to' => '2026-03-13']]]);
        self::assertSame(['Late'], $this->cells('name'));
    }

    public function testTheRecordFormShowsAndReadsAMomentInTheTimeZone(): void
    {
        self::signInAsSuperAdmin($this->client);
        $id = $this->createEvents();
        $this->settings()->save(PreferenceLevel::Workspace, ['timezone' => 'Europe/Rome']);

        $crawler = $this->client->request('GET', \sprintf('/o/event/%s/edit', $id));
        self::assertSame('2026-03-13T00:30', $crawler->filter('input[name="record[starts_at]"]')->attr('value'));

        $this->client->submit($crawler->selectButton('Save')->form(['record[starts_at]' => '2026-03-13T10:00']));
        self::assertResponseRedirects();
        $saved = self::getContainer()->get(RecordFinderInterface::class)->find('event', $id)?->get('starts_at');
        self::assertInstanceOf(\DateTimeInterface::class, $saved);
        self::assertSame('2026-03-13 09:00', \DateTimeImmutable::createFromInterface($saved)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i'));
    }

    public function testTheSettingsPagesHaveTheFormats(): void
    {
        $this->settings()->save(PreferenceLevel::System, ['date_format' => 'dmy_dot']);
        self::signInAsSuperAdmin($this->client);

        $this->client->request('GET', '/admin/settings');
        // Each choice shows what it writes; the first one what the workspace inherits.
        self::assertSelectorTextSame('#preferences_date_format option[value=""]', "System's · 12.03.2024");
        self::assertSelectorTextSame('#preferences_date_format option[value="auto"]', 'From the language · 3/12/2024');
        self::assertSelectorTextSame('#preferences_number_format option[value="dot_comma"]', '1.234,56');
        self::assertSelectorTextSame('#preferences_week_start option[value="monday"]', 'Monday');
        self::assertSelectorTextSame('#preferences_timezone option[value="Europe/Rome"]', '(GMT+01:00) Central European Time (Rome)');

        $this->client->submitForm('Save', ['preferences[date_format]' => 'iso', 'preferences[timezone]' => 'Asia/Tokyo']);
        self::assertResponseRedirects('/admin/settings', 303);
        $this->client->followRedirect();
        self::assertSelectorExists('#preferences_date_format option[value="iso"][selected]');
        self::assertSelectorExists('#preferences_timezone option[value="Asia/Tokyo"][selected]');
    }

    public function testTheAccountChoosesItsFormatsAndItsDevicesTimeZone(): void
    {
        $this->settings()->save(PreferenceLevel::Workspace, ['date_format' => 'iso']);
        self::signIn($this->client, 'anna@example.com');
        $this->client->getCookieJar()->set(new Cookie('md_tz', 'Europe/Rome'));

        $crawler = $this->client->request('GET', '/account/preferences');
        self::assertSelectorTextSame('#formats_date_format option[value=""]', "Workspace's · 2024-03-12");
        self::assertSelectorTextSame('#formats_timezone option[value="auto"]', "This device's · Europe/Rome");
        self::assertSelectorExists('#preferences form#formats[data-controller~="autosave"][data-autosave-reload-value="true"]');
        // In use: the device's zone, automatic; nothing to offer.
        self::assertSelectorNotExists('form#device-timezone');

        $this->client->submit($crawler->filter('form#formats')->form(['formats[date_format]' => 'dmy', 'formats[timezone]' => 'Asia/Tokyo']));
        self::assertResponseRedirects('/account/preferences', 303);
        $formats = $this->users()->profile('anna@example.com')->formats;
        self::assertSame('dmy', $formats['date_format']);
        self::assertSame('Asia/Tokyo', $formats['timezone']);
        self::assertNull($formats['number_format']);

        // Another zone chosen than the device's: the page offers the device's.
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('#formats', 'This device is in Europe/Rome.');
        $this->client->submit($crawler->filter('form#device-timezone')->form());
        self::assertSame('Europe/Rome', $this->users()->profile('anna@example.com')->formats['timezone']);

        // A value no format has is refused.
        $token = (string) $crawler->filter('form#device-timezone input[name="_token"]')->attr('value');
        $this->client->request('POST', '/account/timezone', ['timezone' => 'Mars/Olympus', '_token' => $token]);
        $this->client->followRedirect();
        self::assertSelectorExists('.md-flash--error');
        self::assertSame('Europe/Rome', $this->users()->profile('anna@example.com')->formats['timezone']);
    }

    public function testThePagesWriteTheirDatesInTheFormats(): void
    {
        $this->settings()->save(PreferenceLevel::Workspace, ['timezone' => 'Asia/Tokyo', 'date_format' => 'iso', 'time_format' => '24h']);
        self::signIn($this->client, 'anna@example.com');

        $this->client->request('GET', '/account/sessions');
        // This session, started now: a moment in Tokyo, in ISO.
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Tokyo')))->format('Y-m-d');
        self::assertSelectorTextContains('#sessions tbody tr', $now);
    }

    public function testThePasswordResetEmailWritesTheExpiryInTheAccountsFormats(): void
    {
        self::createUser('anna@example.com');
        $this->users()->changeFormats('anna@example.com', ['timezone' => 'Asia/Tokyo', 'date_format' => 'iso', 'time_format' => '24h']);

        $this->client->request('GET', '/password/forgot');
        $this->client->submitForm('Send the link', ['password_forgot[email]' => 'anna@example.com']);

        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertMatchesRegularExpression('/until \d{4}-\d{2}-\d{2} \d{2}:\d{2} \(Asia\/Tokyo\)/', (string) $email->getTextBody());
    }

    /**
     * Two events: "Late", at 23:30 UTC on 12 March, and "Morning", at 10:00 UTC the same day.
     *
     * @return string the late one's id
     */
    private function createEvents(): string
    {
        $container = self::getContainer();
        ($container->get(CreateObjectHandler::class))(new CreateObjectCommand('event', 'Event', 'Events'));
        ($container->get(CreateFieldHandler::class))(new CreateFieldCommand('event', 'name', 'text', 'Name', isRequired: true));
        ($container->get(CreateFieldHandler::class))(new CreateFieldCommand('event', 'starts_at', 'date', 'Starts at', settings: ['includeTime' => true]));
        ($container->get(CreateFieldHandler::class))(new CreateFieldCommand('event', 'day', 'date', 'Day'));
        ($container->get(CreateFieldHandler::class))(new CreateFieldCommand('event', 'price', 'number', 'Price', settings: ['decimals' => 2]));
        $records = $container->get(RecordManagerInterface::class);
        $late = $records->create(new RecordInput('event', ['name' => 'Late', 'starts_at' => '2026-03-12T23:30', 'day' => '2026-03-12', 'price' => '1234.5']));
        $records->create(new RecordInput('event', ['name' => 'Morning', 'starts_at' => '2026-03-12T10:00', 'day' => '2026-03-12', 'price' => '7']));

        return $late->id;
    }

    /**
     * @return list<string>
     */
    private function cells(string $column): array
    {
        return $this->client->getCrawler()
            ->filter(\sprintf('#gv-tbody-record_event td[data-col-key="%s"]', $column))
            ->each(static fn ($cell): string => trim($cell->text()));
    }

    private function settings(): PreferenceSettings
    {
        return self::getContainer()->get(PreferenceSettings::class);
    }

    private function users(): UserManagerInterface
    {
        return self::getContainer()->get(UserManagerInterface::class);
    }
}
