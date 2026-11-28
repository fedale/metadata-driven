<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\User;

use App\Module\User\Contract\UserManagerInterface;
use App\Tests\Support\CreatesWorkspaces;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;

/**
 * One session per account (SECURITY_SINGLE_SESSION): signing in signs the account out everywhere else,
 * after a confirmation when another session may be in use.
 *
 * Two browsers on one client: each keeps its own cookies (browser()).
 */
final class SingleSessionTest extends WebTestCase
{
    use CreatesWorkspaces;
    use SignsIn;

    private const string EMAIL = 'anna@example.com';

    private KernelBrowser $client;

    /** @var array<string, array<Cookie>> the cookies of the browsers not in use */
    private array $jars = [];
    private string $browser = 'pc1';

    protected function setUp(): void
    {
        self::setSingleSession(true);
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::createUser(self::EMAIL);
    }

    protected function tearDown(): void
    {
        // Off again, as phpunit.dist.xml sets it for the other tests.
        self::setSingleSession(false);
        parent::tearDown();
    }

    public function testSigningInElsewhereAsksThenSignsTheOtherSessionOut(): void
    {
        $this->signInWithPassword();
        self::assertResponseRedirects('/', 302);
        self::assertTrue($this->isSignedIn());

        $this->browser('pc2');
        $this->client->request('GET', '/login');
        $this->client->getCookieJar()->set(new Cookie('MOCKSESSID', 'fixed-by-someone-else'));
        $this->client->submitForm('Sign in', ['email' => self::EMAIL, 'password' => self::PASSWORD]);
        // The password was right, the account is signed in on pc1: the login page asks, in a
        // session of a new id.
        self::assertResponseRedirects('/login', 302);
        self::assertNotSame('fixed-by-someone-else', $this->client->getCookieJar()->get('MOCKSESSID')?->getValue());
        $confirmation = $this->client->followRedirect()->selectButton('Sign in here')->form();
        self::assertSelectorTextContains('dialog.md-dialog', 'Sign out your other sessions?');
        self::assertSelectorNotExists('.md-flash--error');
        // Nothing changed yet: pc1 is still signed in.
        $this->browser('pc1');
        self::assertTrue($this->isSignedIn());

        $this->browser('pc2');
        $this->client->submit($confirmation);
        self::assertResponseRedirects('/', 302);
        self::assertTrue($this->isSignedIn());

        // pc1 is signed out at its next request.
        $this->browser('pc1');
        self::assertFalse($this->isSignedIn());
        // Signing in again there asks again, pc2 being in use now.
        $this->signInWithPassword();
        self::assertResponseRedirects('/login', 302);
    }

    public function testCancellingKeepsTheOtherSession(): void
    {
        $this->signInWithPassword();

        $this->browser('pc2');
        $this->signInWithPassword();
        $this->client->followRedirect();
        $this->client->clickLink('Cancel');
        self::assertSelectorNotExists('dialog.md-dialog');
        self::assertFalse($this->isSignedIn());
        // Cancelled, the confirmation no longer signs in: not without the password again.
        $this->client->request('POST', '/login/takeover');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--error', 'The confirmation expired: sign in again.');
        self::assertFalse($this->isSignedIn());

        $this->browser('pc1');
        self::assertTrue($this->isSignedIn());
    }

    public function testAfterSigningOutNothingIsAsked(): void
    {
        $this->signInWithPassword();
        $this->client->request('GET', '/');
        $this->client->clickLink('Sign out');

        $this->browser('pc2');
        $this->signInWithPassword();
        self::assertResponseRedirects('/', 302);
    }

    public function testTheOtherSessionsKeepMeSignedInCookieStopsWorking(): void
    {
        $this->signInWithPassword(rememberMe: true);
        // The cookie alone signs in, while no one signed in elsewhere.
        $this->forgetTheSession();
        self::assertTrue($this->isSignedIn());

        $this->browser('pc2');
        $this->signInWithPassword();
        $this->client->followRedirect();
        $this->client->submitForm('Sign in here');
        self::assertTrue($this->isSignedIn());

        $this->browser('pc1');
        $this->forgetTheSession();
        self::assertFalse($this->isSignedIn());
    }

    public function testSigningInToAnotherWorkspaceSignsTheFirstOneOut(): void
    {
        $globex = self::createWorkspace(self::getContainer(), 'globex', 'Globex');
        self::getContainer()->get(UserManagerInterface::class)->addToWorkspace(self::EMAIL, $globex->id);
        $this->signInWithPassword();

        $this->browser('pc2');
        $this->onHost('globex.localhost');
        $this->signInWithPassword();
        $this->client->followRedirect();
        $this->client->submitForm('Sign in here');
        self::assertTrue($this->isSignedIn());

        $this->browser('pc1');
        $this->onHost('localhost');
        self::assertFalse($this->isSignedIn());
    }

    public function testAnExpiredConfirmationSignsInAgain(): void
    {
        $this->client->request('POST', '/login/takeover');
        self::assertResponseRedirects('/login', 302);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--error', 'The confirmation expired: sign in again.');
        self::assertFalse($this->isSignedIn());
    }

    public function testWithoutTheSettingSessionsLiveSideBySide(): void
    {
        self::setSingleSession(false);
        $this->signInWithPassword();

        $this->browser('pc2');
        $this->signInWithPassword();
        self::assertResponseRedirects('/', 302);

        $this->browser('pc1');
        self::assertTrue($this->isSignedIn());
    }

    private function signInWithPassword(bool $rememberMe = false): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['email' => self::EMAIL, 'password' => self::PASSWORD, '_remember_me' => $rememberMe]);
    }

    private function onHost(string $host): void
    {
        $this->client->setServerParameter('HTTP_HOST', $host);
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://'.$host);
    }

    private function isSignedIn(): bool
    {
        $this->client->request('GET', '/');

        return $this->client->getResponse()->isSuccessful();
    }

    /**
     * Switches to another browser: its own cookies, the session's and the remember-me one.
     */
    private function browser(string $name): void
    {
        $jar = $this->client->getCookieJar();
        $this->jars[$this->browser] = $jar->all();
        $jar->clear();
        foreach ($this->jars[$name] ?? [] as $cookie) {
            $jar->set($cookie);
        }
        $this->browser = $name;
    }

    /**
     * The browser closed and its session expired: only the "keep me signed in" cookie is left.
     */
    private function forgetTheSession(): void
    {
        $jar = $this->client->getCookieJar();
        foreach ($jar->all() as $cookie) {
            if ('REMEMBERME' !== $cookie->getName()) {
                $jar->expire($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
            }
        }
    }

    private static function setSingleSession(bool $enabled): void
    {
        $_ENV['SECURITY_SINGLE_SESSION'] = $_SERVER['SECURITY_SINGLE_SESSION'] = $enabled ? '1' : '0';
    }
}
