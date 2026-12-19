<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\User;

use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Tests\Support\SignsIn;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;

/**
 * /account: the signed-in user's name and password.
 */
final class AccountControllerTest extends WebTestCase
{
    use SignsIn;

    private const string NEW_PASSWORD = 'a much longer passphrase now';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->clearLimits();
    }

    protected function tearDown(): void
    {
        $this->clearLimits();
        parent::tearDown();
    }

    public function testRenamesTheAccount(): void
    {
        self::signIn($this->client, 'anna@example.com');

        $this->client->request('GET', '/account');
        $this->client->submitForm('Save profile', ['profile[first_name]' => 'Anna', 'profile[last_name]' => 'Magnani']);
        self::assertResponseRedirects('/account', 303);
        $this->client->followRedirect();

        self::assertSelectorTextContains('.md-topbar__user', 'Anna Magnani');
    }

    public function testTheThemeChosenOnTheAccountPageIsKeptInTheProfileAndTheBrowser(): void
    {
        self::signIn($this->client, 'anna@example.com');

        $crawler = $this->client->request('GET', '/account/preferences');
        self::assertSelectorNotExists('html[data-gv-theme]');
        $this->client->submit($crawler->filter('form#theme')->form(['appearance[theme]' => 'dark']));
        self::assertResponseRedirects('/account/preferences', 303);
        self::assertResponseHasCookie('md_theme');
        self::assertSame('dark', $this->users()->profile('anna@example.com')->theme);

        // Without the cookie too: the profile's theme, from the first paint.
        $this->client->getCookieJar()->expire('md_theme');
        $crawler = $this->client->request('GET', '/account/preferences');
        self::assertSelectorExists('html[data-gv-theme="dark"]');
        self::assertSelectorExists('#theme input[value="dark"][checked]');

        // Back to the default, the workspace's or the system's (none: the device's): no theme
        // forced, the browser's copy removed.
        $this->client->submit($crawler->filter('form#theme')->form(['appearance[theme]' => '']));
        self::assertNull($this->users()->profile('anna@example.com')->theme);
        self::assertSame('', (string) $this->client->getResponse()->headers->getCookies()[0]->getValue());
        $this->client->followRedirect();
        self::assertSelectorNotExists('html[data-gv-theme]');
    }

    public function testTheAccountIsAPageEachInTheSidebar(): void
    {
        self::signIn($this->client, 'anna@example.com');
        $crawler = $this->client->request('GET', '/account');

        $links = $crawler->filter('.md-account__nav a')->each(static fn ($link): string => (string) $link->attr('href'));
        self::assertSame(['/account', '/account/preferences', '/account/security', '/account/sessions', '/account/delete'], $links);
        foreach (['/account' => 'Profile', '/account/preferences' => 'Preferences', '/account/security' => 'Security', '/account/sessions' => 'Your sessions', '/account/delete' => 'Delete account'] as $url => $current) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertSelectorTextSame('.md-account__nav a[aria-current="page"]', $current, $url);
        }
        // The second factor's pages mark Security.
        $this->client->request('GET', '/account/2fa/setup');
        self::assertSelectorTextSame('.md-account__nav a[aria-current="page"]', 'Security');

        // One form for the photo and the name, one button.
        $this->client->request('GET', '/account');
        self::assertSelectorCount(1, '#profile form button[type="submit"]:not([form])');
        self::assertSelectorExists('#profile form[name="profile"] input[type="file"][name="profile[photo]"]');
        // The preferences save themselves; their buttons are for the page without JavaScript.
        $this->client->request('GET', '/account/preferences');
        self::assertSelectorExists('#preferences form#theme[data-controller~="autosave"]');
        self::assertSelectorExists('#preferences form#notifications[data-controller~="autosave"] input.gv-switch[role="switch"]');
        // The password's form opens on demand.
        $this->client->request('GET', '/account/security');
        self::assertSelectorExists('#security details:not([open]) form[name="password"]');
        $this->client->request('GET', '/account/sessions');
        self::assertSelectorExists('#sessions .md-table-scroll table');
    }

    public function testAPreferenceSavedInTheBackgroundGetsNoPageAndNoFlash(): void
    {
        self::signIn($this->client, 'anna@example.com');

        $crawler = $this->client->request('GET', '/account/preferences');
        $form = $crawler->filter('form#notifications')->form(['notifications[by_email]' => true]);
        $this->client->request('POST', $form->getUri(), $form->getPhpValues(), [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseStatusCodeSame(204);
        self::assertTrue($this->users()->profile('anna@example.com')->notifyByEmail);

        $crawler = $this->client->request('GET', '/account/preferences');
        $form = $crawler->filter('form#theme')->form(['appearance[theme]' => 'dark']);
        $this->client->request('POST', $form->getUri(), $form->getPhpValues(), [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseStatusCodeSame(204);
        self::assertResponseCookieValueSame('md_theme', 'dark');
        self::assertSame('dark', $this->users()->profile('anna@example.com')->theme);

        $this->client->request('GET', '/account/preferences');
        self::assertSelectorNotExists('.md-flash--success', 'No flash left for the next page.');
    }

    public function testTheAccountMenuOfTheTopBar(): void
    {
        self::signIn($this->client, 'anna@example.com');
        $this->client->request('GET', '/');

        // Closed until the avatar opens it (user-menu controller).
        self::assertSelectorExists('.md-user-menu button.md-user-menu__toggle[aria-expanded="false"][aria-controls="md-user-menu-panel"]');
        self::assertSelectorExists('#md-user-menu-panel[hidden]');
        self::assertSelectorTextContains('.md-user-menu__email', 'anna@example.com');
        self::assertSelectorExists('.md-user-menu a.md-user-menu__item[href="/account"]');
        self::assertSelectorExists('.md-user-menu a.md-user-menu__item[href="/account/preferences#notifications"]');
        self::assertSelectorExists('.md-user-menu a.md-user-menu__item--danger[href="/logout"]');
        // The language and the theme: the one in use pressed; the device's until one is chosen.
        self::assertSelectorTextSame('.md-user-menu .md-locale [aria-pressed="true"]', 'EN');
        self::assertSelectorExists('.md-user-menu .md-theme-form button[name="theme"][value="auto"][aria-pressed="true"]');
        // Signed in, the theme is chosen in the menu only.
        self::assertSelectorNotExists('.md-topbar > .md-theme, .md-topbar > .md-theme-form');
    }

    /**
     * The console is on a host of its own, which no page of a workspace links to but this entry,
     * a system admin's only.
     */
    public function testASystemAdminFindsTheConsoleInTheAccountMenu(): void
    {
        $link = '.md-user-menu a.md-user-menu__item[href="http://console.localhost/console"]';
        self::signIn($this->client, 'anna@example.com');
        $this->client->request('GET', '/');
        self::assertSelectorNotExists($link);

        // The flag is read on every request: no new sign-in needed, either way.
        $this->users()->setSystemAdmin('anna@example.com', true);
        $this->client->request('GET', '/');
        self::assertSelectorExists($link);
        self::assertSelectorTextContains($link, 'System console');

        // On the console itself, no link to it.
        $this->client->getCookieJar()->clear();
        $this->client->setServerParameter('HTTP_HOST', 'console.localhost');
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['email' => 'anna@example.com', 'password' => self::PASSWORD]);
        $this->client->request('GET', '/console');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.md-user-menu');
        self::assertSelectorNotExists('.md-user-menu a.md-user-menu__item[href$="/console"]');
    }

    public function testTheThemeChosenInTheAccountMenuIsSavedInTheProfile(): void
    {
        self::signIn($this->client, 'anna@example.com');

        $crawler = $this->client->request('GET', '/account');
        $this->client->submit($crawler->filter('.md-user-menu .md-theme-form button[value="light"]')->form());
        self::assertResponseStatusCodeSame(204);
        self::assertResponseCookieValueSame('md_theme', 'light');
        self::assertSame('light', $this->users()->profile('anna@example.com')->theme);

        $crawler = $this->client->request('GET', '/account');
        self::assertSelectorExists('.md-user-menu .md-theme-form button[value="light"][aria-pressed="true"]');

        // The device's: no theme forced, whatever the workspace's; the browser keeps that choice too.
        $this->client->submit($crawler->filter('.md-user-menu .md-theme-form button[value="auto"]')->form());
        self::assertResponseStatusCodeSame(204);
        self::assertResponseCookieValueSame('md_theme', 'auto');
        self::assertSame('auto', $this->users()->profile('anna@example.com')->theme);

        // "" inherits the workspace's again: the browser's copy removed.
        $token = (string) $crawler->filter('.md-theme-form input[name="_token"]')->attr('value');
        $this->client->request('POST', '/account/theme', ['theme' => '', '_token' => $token]);
        self::assertResponseStatusCodeSame(204);
        self::assertNull($this->users()->profile('anna@example.com')->theme);

        $this->client->request('POST', '/account/theme', ['theme' => 'sepia', '_token' => $token]);
        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->users()->profile('anna@example.com')->theme);
    }

    public function testChangesThePasswordKeepingThisSessionAndEndingTheOthers(): void
    {
        self::signIn($this->client, 'anna@example.com');
        $this->client->request('GET', '/');
        // Anna's session on another device: a session of its own.
        $before = $this->client->getCookieJar()->get('MOCKSESSID');
        self::assertInstanceOf(Cookie::class, $before);
        $this->client->getCookieJar()->clear();
        $this->client->loginUser(self::getContainer()->get(UserProvider::class)->loadUserByIdentifier('anna@example.com'));
        self::assertNotSame($before->getValue(), $this->client->getCookieJar()->get('MOCKSESSID')?->getValue());

        $this->client->request('GET', '/account/security');
        $this->client->submitForm('Change the password', [
            'password[current]' => self::PASSWORD,
            'password[new][first]' => self::NEW_PASSWORD,
            'password[new][second]' => self::NEW_PASSWORD,
        ]);
        self::assertResponseRedirects('/account/security', 303);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful('This session goes on.');

        // Only the other device's cookie, as that device would send.
        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set($before);
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login', 302, 'The other one ended.');

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['email' => 'anna@example.com', 'password' => self::NEW_PASSWORD]);
        self::assertResponseRedirects('/', 302);
    }

    public function testRefusesAWrongCurrentPasswordOrTwoNewOnesThatDiffer(): void
    {
        self::signIn($this->client, 'anna@example.com');

        $this->client->request('GET', '/account/security');
        $this->client->submitForm('Change the password', [
            'password[current]' => 'not her password at all',
            'password[new][first]' => self::NEW_PASSWORD,
            'password[new][second]' => self::NEW_PASSWORD,
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'This is not the password of the account.');

        $this->client->submitForm('Change the password', [
            'password[current]' => self::PASSWORD,
            'password[new][first]' => self::NEW_PASSWORD,
            'password[new][second]' => 'something else entirely',
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'The two new passwords differ.');
    }

    /**
     * A session left open is no way to guess the password: five tries a quarter of an hour.
     */
    public function testLimitsTheTriesAtTheCurrentPassword(): void
    {
        self::signIn($this->client, 'anna@example.com');
        $fields = static fn (string $current): array => [
            'password[current]' => $current,
            'password[new][first]' => self::NEW_PASSWORD,
            'password[new][second]' => self::NEW_PASSWORD,
        ];
        for ($i = 0; $i < 5; ++$i) {
            $this->client->request('GET', '/account/security');
            $this->client->submitForm('Change the password', $fields('not her password at all'));
        }

        $this->client->request('GET', '/account/security');
        $this->client->submitForm('Change the password', $fields(self::PASSWORD));

        self::assertSelectorTextContains('main', 'Too many tries');
    }

    public function testASystemAdminHasTheirAccountOnTheConsoleToo(): void
    {
        self::createUser('olga@example.com');
        self::getContainer()->get(UserManagerInterface::class)->setSystemAdmin('olga@example.com', true);
        $this->client->setServerParameter('HTTP_HOST', 'console.localhost');
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['email' => 'olga@example.com', 'password' => self::PASSWORD]);

        $this->client->request('GET', '/account');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'olga@example.com');
        // Its pages too, but not the deletion, which does not answer there.
        foreach (['/account/preferences', '/account/security', '/account/sessions'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
        }
        self::assertSelectorNotExists('.md-account__nav a[href="/account/delete"]');
    }

    private function users(): UserManagerInterface
    {
        $users = self::getContainer()->get(UserManagerInterface::class);
        self::assertInstanceOf(UserManagerInterface::class, $users);

        return $users;
    }

    private function clearLimits(): void
    {
        $limits = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $limits);
        $limits->clear();
    }
}
