<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\User;

use App\Module\User\Application\Session\SessionRecord;
use App\Module\User\Application\Session\SessionRegistry;
use App\Module\User\Application\Session\UserSessions;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Shared\Workspace\CurrentWorkspace;
use App\Tests\Support\SignsIn;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The sessions' registry (docs/access.md, "Your sessions"): every browser signed in is a record,
 * and a revoked record signs its session and its "keep me signed in" cookie out.
 */
class UserSessionsTest extends WebTestCase
{
    use SignsIn;

    private const string EMAIL = 'anna@example.com';

    private KernelBrowser $client;
    private string $userId;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $this->client->setServerParameter('REMOTE_ADDR', '203.0.113.77');
        $this->client->setServerParameter('HTTP_USER_AGENT', 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0');
        $this->userId = self::getContainer()->get(UserManagerInterface::class)->createUser(self::EMAIL, self::PASSWORD, 'Ada', 'Lovelace');
    }

    public function testSigningInRegistersTheSessionAndSigningOutRevokesIt(): void
    {
        $this->signInWithPassword();

        $sessions = $this->sessions();
        self::assertCount(1, $sessions);
        self::assertSame('203.0.113.0', $sessions[0]->ip, 'The address truncated to its /24.');
        self::assertStringContainsString('Firefox/140.0', (string) $sessions[0]->userAgent);
        self::assertSame(self::getContainer()->get(CurrentWorkspace::class)->id(), $sessions[0]->workspaceId);

        $this->client->request('GET', '/');
        $this->client->clickLink('Sign out');
        self::assertSame([], $this->sessions());
        self::assertTrue($this->registry()->find($sessions[0]->id)?->isRevoked());
    }

    public function testARevokedSessionIsSignedOutWithItsCookie(): void
    {
        $this->signInWithPassword(rememberMe: true);
        self::assertSame(1, $this->rememberMeTokens());
        $rememberMe = $this->client->getCookieJar()->get('REMEMBERME');
        self::assertInstanceOf(Cookie::class, $rememberMe);

        self::getContainer()->get(UserSessions::class)->revoke($this->sessions()[0]->id);
        self::assertSame(0, $this->rememberMeTokens());

        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login', 302);
        // Nor does its cookie sign it in again, kept by a browser that ignored its deletion.
        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set($rememberMe);
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login', 302);
    }

    public function testTheCookieSigningInAgainGoesOnWithItsSession(): void
    {
        $this->signInWithPassword(rememberMe: true);
        $id = $this->sessions()[0]->id;

        $this->onlyTheCookie();
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();

        self::assertSame([$id], array_map(static fn (SessionRecord $session): string => $session->id, $this->sessions()));
    }

    public function testChangingTheNameKeepsTheSession(): void
    {
        $this->signInWithPassword();
        $id = $this->sessions()[0]->id;

        $this->client->request('GET', '/account');
        $this->client->submitForm('Save profile', ['profile[first_name]' => 'Augusta', 'profile[last_name]' => 'King']);
        self::assertResponseRedirects('/account', 303);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        self::assertSame([$id], array_map(static fn (SessionRecord $session): string => $session->id, $this->sessions()));
    }

    public function testChangingThePasswordRevokesEverySession(): void
    {
        $this->signInWithPassword();

        self::getContainer()->get(UserManagerInterface::class)->changePassword(self::EMAIL, self::PASSWORD, 'a brand new passphrase');

        self::assertSame([], $this->sessions());
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login', 302);
    }

    public function testASessionOfBeforeTheRegistryGetsARecord(): void
    {
        $this->client->loginUser(self::getContainer()->get(UserProvider::class)->loadUserByIdentifier(self::EMAIL));
        self::assertSame([], $this->sessions());

        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        $sessions = $this->sessions();
        self::assertCount(1, $sessions);

        // The session holds its id now: revoking it signs it out.
        self::getContainer()->get(UserSessions::class)->revoke($sessions[0]->id);
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login', 302);
    }

    public function testRemovingTheMembershipRevokesTheSessionsOfTheWorkspace(): void
    {
        $this->signInWithPassword();

        self::getContainer()->get(UserManagerInterface::class)->removeFromWorkspace(self::EMAIL, self::getContainer()->get(CurrentWorkspace::class)->id());

        self::assertSame([], $this->sessions());
    }

    public function testTheCollectorDeletesTheSessionsEndedLongAgo(): void
    {
        $now = new \DateTimeImmutable();
        $this->registry()->start(new SessionRecord('ended', $this->userId, null, $now->modify('-40 days'), $now->modify('-40 days'), $now->modify('-39 days')));
        $this->signInWithPassword();

        $command = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('user:sessions:gc'));
        self::assertSame(Command::SUCCESS, $command->execute([]));
        self::assertStringContainsString('1 session(s)', $command->getDisplay());
        self::assertNull($this->registry()->find('ended'));
        self::assertCount(1, $this->sessions());

        self::assertSame(Command::INVALID, $command->execute(['--days' => '0']));
    }

    protected function signInWithPassword(bool $rememberMe = false): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['email' => self::EMAIL, 'password' => self::PASSWORD, '_remember_me' => $rememberMe]);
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

    /**
     * @return list<SessionRecord>
     */
    private function sessions(): array
    {
        return $this->registry()->activeFor($this->userId, new \DateTimeImmutable());
    }

    private function registry(): SessionRegistry
    {
        return self::getContainer()->get(SessionRegistry::class);
    }

    private function rememberMeTokens(): int
    {
        $count = self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM core.rememberme_token WHERE username = ?', [self::EMAIL]);
        self::assertIsInt($count);

        return $count;
    }
}
