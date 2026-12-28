<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Preference;

use App\Module\Preference\Application\PreferenceSettings;
use App\Module\Preference\Contract\Preference;
use App\Module\Preference\Contract\PreferenceLevel;
use App\Module\Preference\Contract\PreferencesInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Tests\Support\ReadsSystemAdminLog;
use App\Tests\Support\SignsIn;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;

/**
 * The theme and the language at three levels: the system's (/console/settings), the workspace's
 * (/admin/settings) and the account's (/account), each inheriting the one above.
 */
final class PreferenceSettingsTest extends WebTestCase
{
    use ReadsSystemAdminLog;
    use SignsIn;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $limits = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $limits);
        $limits->clear();
    }

    public function testTheWorkspaceChoosesTheThemeAndTheLanguageOfItsMembers(): void
    {
        self::signInAsSuperAdmin($this->client);
        $this->client->request('GET', '/');
        $this->client->clickLink('Settings');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Workspace settings');
        // Nothing chosen above: the first choice inherits automatic.
        self::assertSelectorTextSame('#preferences_theme option[value=""]', "Default · Device's");
        self::assertSelectorTextSame('#preferences_locale option[value=""]', "Default · Browser's");

        $this->client->submitForm('Save', ['preferences[theme]' => 'dark', 'preferences[locale]' => 'it']);
        self::assertResponseRedirects('/admin/settings', 303);
        $this->client->followRedirect();
        // The message in the language it was saved in; the page in the new one.
        self::assertSelectorTextContains('.md-flash--success', 'Settings saved.');
        self::assertSelectorExists('html[lang="it"][data-gv-theme="dark"]');
        // Repeated on <body>, which a Turbo visit replaces: assets/app.js copies it onto <html>.
        self::assertSelectorExists('body[data-md-theme="dark"]');
        self::assertSelectorExists('#preferences_theme option[value="dark"][selected]');

        // A member who chose nothing gets them; their own choice comes first.
        $this->client->getCookieJar()->clear();
        self::signIn($this->client, 'bea@example.com');
        $this->client->request('GET', '/account');
        self::assertSelectorExists('html[lang="it"][data-gv-theme="dark"]');

        $this->users()->changeTheme('bea@example.com', 'light');
        $this->users()->changeLocale('bea@example.com', 'en');
        $this->client->request('GET', '/account');
        self::assertSelectorExists('html[lang="en"][data-gv-theme="light"]');

        // The device's, whatever the workspace's: no theme forced.
        $this->users()->changeTheme('bea@example.com', 'auto');
        $this->client->request('GET', '/account');
        self::assertSelectorNotExists('html[data-gv-theme]');
        self::assertSelectorExists('body[data-md-theme="auto"]');
    }

    public function testOnlyWhoHoldsThePermissionChangesThem(): void
    {
        self::signIn($this->client, 'bea@example.com');
        $this->client->request('GET', '/');
        self::assertSelectorNotExists('.md-topbar__nav a[href="/admin/settings"]');

        foreach (['/admin/settings', '/admin/settings/branding', '/admin/settings/layout'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403, $url);
        }
    }

    public function testTheSettingsOpenToGeneralBrandingAndLayoutInTheSidebar(): void
    {
        self::signIn($this->client, 'anna@example.com', ['admin.settings']);
        $crawler = $this->client->request('GET', '/admin/settings');
        self::assertSelectorTextSame('.md-side-nav__item--current', 'Settings');
        self::assertSame(['General', 'Branding', 'Layout', 'Grids', 'Assistant'], $crawler->filter('details.md-side-nav__group[open] .md-side-nav__child')->each(static fn ($link): string => trim($link->text())));
        foreach (['/admin/settings' => 'General', '/admin/settings/branding' => 'Branding', '/admin/settings/layout' => 'Layout'] as $url => $current) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertSelectorTextSame('.md-side-nav__child[aria-current="page"]', $current, $url);
        }
    }

    public function testTheAccountPageShowsWhatTheAccountInherits(): void
    {
        $this->settings()->save(PreferenceLevel::Workspace, ['theme' => 'dark', 'locale' => 'it']);
        self::signIn($this->client, 'anna@example.com');

        $crawler = $this->client->request('GET', '/account/preferences');
        // The first card inherits the workspace's dark theme, and draws it.
        self::assertSelectorExists('#theme input[value=""][checked][data-theme-effective="dark"]');
        self::assertSelectorTextContains('#theme .md-theme-card', 'Dello spazio di lavoro · Scuro');
        self::assertSelectorCount(4, '#theme .md-theme-card');
        self::assertSelectorTextSame('#language option[value=""]', 'Dello spazio di lavoro · Italiano');
        self::assertSelectorExists('#preferences form#language[data-controller~="autosave"][data-autosave-reload-value="true"]');

        $this->client->submit($crawler->filter('form#language')->form(['language[locale]' => 'en']));
        self::assertResponseRedirects('/account/preferences', 303);
        self::assertSame('en', $this->users()->profile('anna@example.com')->locale);
        $this->client->followRedirect();
        self::assertSelectorExists('html[lang="en"][data-gv-theme="dark"]');

        // Inheriting again.
        $this->client->submit($this->client->getCrawler()->filter('form#language')->form(['language[locale]' => '']));
        self::assertNull($this->users()->profile('anna@example.com')->locale);
        $this->client->followRedirect();
        self::assertSelectorExists('html[lang="it"]');
    }

    public function testTheSignInPageHasTheWorkspacesThemeAndLanguage(): void
    {
        $this->settings()->save(PreferenceLevel::Workspace, ['theme' => 'dark', 'locale' => 'it']);

        $this->client->request('GET', '/login');
        self::assertSelectorExists('html[lang="it"][data-gv-theme="dark"]');

        // The browser's own choice (the toggle, or an account's on this browser) comes first.
        $this->client->getCookieJar()->set(new Cookie('md_theme', 'light'));
        $this->client->request('GET', '/login');
        self::assertSelectorExists('html[data-gv-theme="light"]');
        $this->client->getCookieJar()->set(new Cookie('md_theme', 'auto'));
        $this->client->request('GET', '/login');
        self::assertSelectorNotExists('html[data-gv-theme]');
    }

    public function testTheSystemAdminChoosesTheDefaultsOfEveryWorkspaceOnTheConsole(): void
    {
        self::createUser('olga@example.com');
        $this->users()->setSystemAdmin('olga@example.com', true);
        $this->client->setServerParameter('HTTP_HOST', 'console.localhost');
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://console.localhost');
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['email' => 'olga@example.com', 'password' => self::PASSWORD]);

        $this->client->request('GET', '/console');
        $this->client->clickLink('Settings');
        self::assertSelectorTextContains('h1', 'System settings');
        // At the system's level, nothing chosen is automatic: no "inherit".
        self::assertSelectorTextSame('#preferences_theme option[value=""]', "Device's");
        self::assertSelectorNotExists('#preferences_theme option[value="auto"]');

        $this->client->submitForm('Save', ['preferences[theme]' => 'dark', 'preferences[locale]' => 'it']);
        self::assertResponseRedirects('/console/settings', 303);
        // Read before the next request: what changed, from what to what.
        $changes = self::systemAdminLine('settings.system_changed')->context['details'];
        self::assertSame(['old' => null, 'new' => 'dark'], \is_array($changes) ? $changes['theme'] : null);
        self::assertSame(['old' => null, 'new' => 'it'], \is_array($changes) ? $changes['locale'] : null);
        $this->client->followRedirect();
        self::assertSelectorExists('html[lang="it"][data-gv-theme="dark"]');
        self::assertSame('dark', $this->preferences()->storedAt(Preference::Theme, PreferenceLevel::System));
        self::assertSame('it', $this->preferences()->storedAt(Preference::Locale, PreferenceLevel::System));
    }

    private function settings(): PreferenceSettings
    {
        return self::getContainer()->get(PreferenceSettings::class);
    }

    private function preferences(): PreferencesInterface
    {
        return self::getContainer()->get(PreferencesInterface::class);
    }

    private function users(): UserManagerInterface
    {
        return self::getContainer()->get(UserManagerInterface::class);
    }
}
