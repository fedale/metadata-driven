<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\User;

use App\Module\User\Contract\UserManagerInterface;
use App\Tests\Support\SignsIn;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;

/**
 * "Keep me signed in" as persistent tokens: one row of core.rememberme_token per cookie.
 */
final class RememberMeTokensTest extends WebTestCase
{
    use SignsIn;

    private const string EMAIL = 'anna@example.com';
    private const string NEW_PASSWORD = 'a brand new passphrase';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        self::createUser(self::EMAIL);
    }

    public function testACookieIsARowUntilSigningOut(): void
    {
        $this->signInRemembered();
        self::assertSame(1, $this->tokens());

        // The cookie alone signs in.
        $this->onlyTheCookie();
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();

        $this->client->clickLink('Sign out');
        self::assertSame(0, $this->tokens());
    }

    public function testChangingThePasswordEndsTheCookies(): void
    {
        $this->signInRemembered();
        self::getContainer()->get(UserManagerInterface::class)->changePassword(self::EMAIL, self::PASSWORD, self::NEW_PASSWORD);

        $this->onlyTheCookie();
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login', 302);
        // A cookie that fails is deleted with its row.
        self::assertSame(0, $this->tokens());
    }

    public function testACookieUsedAfterItsTokenChangedIsTakenForAStolenOne(): void
    {
        $this->signInRemembered();
        // Someone else used a copy of the cookie: its token was renewed for them.
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE core.rememberme_token SET value = 'renewed-for-the-copy' WHERE username = ?", [self::EMAIL]);

        $this->onlyTheCookie();
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login', 302);
        self::assertSame(0, $this->tokens());
    }

    private function signInRemembered(): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['email' => self::EMAIL, 'password' => self::PASSWORD, '_remember_me' => true]);
        self::assertResponseRedirects('/', 302);
    }

    /**
     * The browser closed and its session expired: only the "keep me signed in" cookie is left.
     */
    private function onlyTheCookie(): void
    {
        $jar = $this->client->getCookieJar();
        $rememberMe = $jar->get('REMEMBERME');
        self::assertInstanceOf(Cookie::class, $rememberMe);
        $jar->clear();
        $jar->set($rememberMe);
    }

    private function tokens(): int
    {
        $count = self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM core.rememberme_token WHERE username = ?', [self::EMAIL]);
        self::assertIsInt($count);

        return $count;
    }
}
