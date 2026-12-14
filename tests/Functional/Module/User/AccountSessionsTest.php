<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\User;

use App\Module\User\Application\Session\SessionRecord;
use App\Module\User\Application\Session\SessionRegistry;
use App\Module\User\Contract\UserManagerInterface;
use App\Tests\Support\SignsIn;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;

/**
 * "Your sessions" on the account page: the account's sessions, any of which but this one it signs out.
 *
 * Two browsers on one client: each keeps its own cookies and user agent (browser()).
 */
final class AccountSessionsTest extends WebTestCase
{
    use SignsIn;

    private const string EMAIL = 'anna@example.com';
    private const array USER_AGENTS = [
        'laptop' => 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0',
        'phone' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1',
    ];

    private KernelBrowser $client;
    private string $userId;

    /** @var array<string, array<Cookie>> the cookies of the browsers not in use */
    private array $jars = [];
    private string $browser = 'laptop';

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $this->client->setServerParameter('REMOTE_ADDR', '198.51.100.23');
        $this->client->setServerParameter('HTTP_USER_AGENT', self::USER_AGENTS['laptop']);
        $this->userId = self::getContainer()->get(UserManagerInterface::class)->createUser(self::EMAIL, self::PASSWORD, 'Ada', 'Lovelace');
    }

    public function testListsTheSessionsThisOneFirst(): void
    {
        $this->signInWithPassword();
        $this->browser('phone');
        $this->signInWithPassword();

        $crawler = $this->client->request('GET', '/account/sessions');
        self::assertResponseIsSuccessful();
        $rows = $crawler->filter('#sessions tbody tr');
        self::assertCount(2, $rows);
        // This one, the phone, first: its badge instead of a button.
        self::assertStringContainsString('Safari on iOS', $rows->eq(0)->text());
        self::assertStringContainsString('This session', $rows->eq(0)->text());
        self::assertCount(0, $rows->eq(0)->filter('button'));
        self::assertStringContainsString('Firefox on Linux', $rows->eq(1)->text());
        self::assertStringContainsString('198.51.100.0', $rows->eq(1)->text());
        self::assertStringContainsString('Default', $rows->eq(1)->text(), 'The workspace\'s name.');
        self::assertSelectorExists('#sessions button:contains("Sign out all other sessions")');
    }

    public function testSignsOutAnotherSession(): void
    {
        $this->signInWithPassword();
        $this->browser('phone');
        $this->signInWithPassword();

        $crawler = $this->client->request('GET', '/account/sessions');
        // The row's button: "Sign out all other sessions", above the table, would match the words too.
        $this->client->submit($crawler->filter('#sessions tbody')->selectButton('Sign out')->form());
        self::assertResponseRedirects('/account/sessions', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash', 'That session is signed out.');
        self::assertCount(1, $this->client->getCrawler()->filter('#sessions tbody tr'));
        self::assertSelectorNotExists('#sessions button:contains("Sign out all other sessions")');

        $this->browser('laptop');
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login', 302);
    }

    public function testSignsOutAllTheOthers(): void
    {
        $this->signInWithPassword();
        $this->browser('phone');
        $this->signInWithPassword();
        $this->browser('tablet');
        $this->signInWithPassword();

        $this->client->request('GET', '/account/sessions');
        $this->client->submitForm('Sign out all other sessions');
        self::assertResponseRedirects('/account/sessions', 303);
        self::assertCount(1, $this->registry()->activeFor($this->userId, new \DateTimeImmutable()));

        foreach (['laptop', 'phone'] as $other) {
            $this->browser($other);
            $this->client->request('GET', '/');
            self::assertResponseRedirects('/login', 302, $other);
        }
        $this->browser('tablet');
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
    }

    public function testNeitherThisSessionNorAnotherAccountsIsFound(): void
    {
        $bob = self::getContainer()->get(UserManagerInterface::class)->createUser('bob@example.com', self::PASSWORD);
        $now = new \DateTimeImmutable();
        $this->registry()->start(new SessionRecord(str_repeat('b', 32), $bob, null, $now, $now, $now->modify('+1 hour')));
        $this->signInWithPassword();
        $crawler = $this->client->request('GET', '/account/sessions');
        // The token of the forms of the page (stateless: the request's origin checks it).
        $token = (string) $crawler->filter('input[name=_token]')->first()->attr('value');
        $mine = $this->registry()->activeFor($this->userId, $now)[0]->id;

        foreach ([str_repeat('b', 32), $mine] as $id) {
            $this->client->request('POST', \sprintf('/account/sessions/%s/revoke', $id), ['_token' => $token]);
            self::assertResponseStatusCodeSame(404, $id);
        }
        self::assertFalse($this->registry()->find(str_repeat('b', 32))?->isRevoked());
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful('This session goes on.');
    }

    public function testTheButtonsNeedTheirToken(): void
    {
        $this->signInWithPassword();
        $this->browser('phone');
        $this->signInWithPassword();
        $other = array_values(array_filter(
            $this->registry()->activeFor($this->userId, new \DateTimeImmutable()),
            fn (SessionRecord $session): bool => str_contains((string) $session->userAgent, 'Firefox'),
        ))[0]->id;

        // An invalid token is an authentication error for Symfony (#[IsCsrfTokenValid]): back to the
        // login page, nothing signed out.
        $this->client->request('POST', \sprintf('/account/sessions/%s/revoke', $other), ['_token' => 'forged']);
        self::assertResponseRedirects('/login', 302);
        $this->client->request('POST', '/account/sessions/revoke-others', ['_token' => 'forged']);
        self::assertResponseRedirects('/login', 302);
        self::assertCount(2, $this->registry()->activeFor($this->userId, new \DateTimeImmutable()));
    }

    private function signInWithPassword(): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['email' => self::EMAIL, 'password' => self::PASSWORD]);
        self::assertResponseRedirects('/', 302);
    }

    /**
     * Switches to another browser: its own cookies and user agent.
     */
    private function browser(string $name): void
    {
        $jar = $this->client->getCookieJar();
        $this->jars[$this->browser] = $jar->all();
        $jar->clear();
        foreach ($this->jars[$name] ?? [] as $cookie) {
            $jar->set($cookie);
        }
        $this->client->setServerParameter('HTTP_USER_AGENT', self::USER_AGENTS[$name] ?? 'Mozilla/5.0 (iPad; CPU OS 18_1 like Mac OS X) Version/18.1 Safari/604.1');
        $this->browser = $name;
    }

    private function registry(): SessionRegistry
    {
        return self::getContainer()->get(SessionRegistry::class);
    }
}
