<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\User;

use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Api\Application\ApiKeyManager;
use App\Module\Api\Domain\ApiKeyScope;
use App\Module\User\Contract\UserManagerInterface;
use App\Shared\Workspace\Workspace;
use App\Shared\Workspace\Workspaces;
use App\Shared\Workspace\WorkspaceSessions;
use App\Tests\Support\SignsIn;
use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * A member's change of email: a link to the new address, the change when its page's button is
 * pressed, what the account had by its old email moved along, a notice to the old address.
 */
final class EmailChangeControllerTest extends WebTestCase
{
    use SignsIn;

    private const string EMAIL = 'anna@example.com';
    private const string NEW_EMAIL = 'anna.rossi@example.com';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $limits = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $limits);
        $limits->clear();
    }

    public function testTheNewAddressTakesEffectOnceItsLinkIsFollowedAndTheAccountMovesAlong(): void
    {
        self::signIn($this->client, self::EMAIL, [Permissions::API_TOKENS]);
        $token = $this->within(fn () => self::getContainer()->get(ApiKeyManager::class)->createPersonal('Sync', self::EMAIL, ApiKeyScope::Read, 30));
        $users = self::getContainer()->get(UserManagerInterface::class);
        $users->invite('marco@example.com', $this->workspace()->id, self::EMAIL, true);
        $this->client->request('GET', '/account/security');
        $session = $this->client->getCookieJar()->get('MOCKSESSID');
        self::assertInstanceOf(Cookie::class, $session);

        $path = $this->ask(' Anna.Rossi@Example.com ');

        // Nothing changes until the link is followed, nor by opening it (a mail scanner does).
        $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
        self::assertSelectorTextContains('main', self::NEW_EMAIL);
        self::assertSame(self::EMAIL, $users->profile(self::EMAIL)->email);

        $this->client->submitForm('Change my email');
        self::assertResponseRedirects('/login', 303);
        self::assertEmailCount(1);
        $notice = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $notice);
        self::assertSame([self::EMAIL], array_map(static fn (Address $to): string => $to->getAddress(), $notice->getTo()), 'The old address is told.');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', self::NEW_EMAIL);

        // The kernel rebooted for the requests: the manager of before holds the account as it was.
        $users = self::getContainer()->get(UserManagerInterface::class);
        $profile = $users->profile(self::NEW_EMAIL);
        self::assertTrue($profile->emailVerified, 'Proved by the link mailed to it.');
        self::assertNotContains(self::EMAIL, $users->membersOf($this->workspace()->id));
        self::assertContains(self::NEW_EMAIL, $users->membersOf($this->workspace()->id));
        $this->within(function () use ($token): void {
            self::assertSame([], self::getContainer()->get(WorkspaceRolesInterface::class)->assignmentsOf(self::EMAIL));
            self::assertContains(Permissions::API_TOKENS, self::getContainer()->get(WorkspaceRolesInterface::class)->assignmentsOf(self::NEW_EMAIL));
            self::assertSame([$token->key->id], array_map(static fn ($key): string => $key->id, self::getContainer()->get(ApiKeyManager::class)->ownedBy(self::NEW_EMAIL)));
        });
        $connection = self::getContainer()->get(Connection::class);
        self::assertSame(self::NEW_EMAIL, $connection->fetchOne('SELECT invited_by FROM core.workspace_invitation WHERE email = ?', ['marco@example.com']));

        // Once.
        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(404);

        // The session of before, signed in by the old address, is over.
        $this->client->getCookieJar()->set($session);
        $this->client->request('GET', '/account');
        self::assertResponseRedirects('/login');
    }

    public function testATakenAddressGetsTheSameAnswerAndNoLink(): void
    {
        self::createUser('marco@example.com');
        self::signIn($this->client, self::EMAIL);
        $this->client->request('GET', '/account/security');

        $this->client->submitForm('Send the link', ['email_change[new_email]' => 'marco@example.com', 'email_change[password]' => self::PASSWORD]);

        // The notice to the old address only, as for a free address: no link.
        self::assertEmailCount(1);
        self::assertSame([self::EMAIL], self::recipients(0));
        self::assertResponseRedirects('/account/security#email', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'If marco@example.com can be used');
    }

    public function testTheCurrentPasswordIsAskedFor(): void
    {
        self::signIn($this->client, self::EMAIL);
        $this->client->request('GET', '/account/security');

        $this->client->submitForm('Send the link', ['email_change[new_email]' => self::NEW_EMAIL, 'email_change[password]' => 'not the password at all']);

        self::assertEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--error', 'This is not the password of the account.');
    }

    public function testAnAddressTakenSinceTheRequestIsRefused(): void
    {
        self::signIn($this->client, self::EMAIL);
        $this->client->request('GET', '/account/security');
        $path = $this->ask(self::NEW_EMAIL);
        self::createUser(self::NEW_EMAIL);

        $this->client->request('GET', $path);
        $this->client->submitForm('Change my email');

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'already exists');
        self::assertSame(self::EMAIL, self::getContainer()->get(UserManagerInterface::class)->profile(self::EMAIL)->email);
    }

    public function testANewPasswordCancelsAPendingChange(): void
    {
        self::signIn($this->client, self::EMAIL);
        $this->client->request('GET', '/account/security');
        $path = $this->ask(self::NEW_EMAIL);

        self::getContainer()->get(UserManagerInterface::class)->changePassword(self::EMAIL, self::PASSWORD, 'a brand new passphrase');

        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAnotherRequestCancelsThePendingOneWhateverTheAddress(): void
    {
        self::createUser('marco@example.com');
        self::signIn($this->client, self::EMAIL);
        $this->client->request('GET', '/account/security');
        $path = $this->ask(self::NEW_EMAIL);

        $this->client->submitForm('Send the link', ['email_change[new_email]' => 'marco@example.com', 'email_change[password]' => self::PASSWORD]);

        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(404, 'Taken or not, the address asked for after cancels the link of before.');
    }

    public function testAPasswordLinkMailedToTheOldAddressNoLongerWorks(): void
    {
        self::signIn($this->client, self::EMAIL);
        $this->client->request('GET', '/account/security');
        $path = $this->ask(self::NEW_EMAIL);
        $reset = self::getContainer()->get(UserManagerInterface::class)->requestPasswordReset(self::EMAIL);
        self::assertNotNull($reset);

        $this->client->request('GET', $path);
        $this->client->submitForm('Change my email');
        self::assertResponseRedirects('/login', 303);

        $this->client->request('GET', '/password/reset/'.$reset->token);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return list<string> the addresses the request's mail $index went to
     */
    private static function recipients(int $index): array
    {
        $message = self::getMailerMessage($index);
        self::assertInstanceOf(Email::class, $message);

        return array_values(array_map(static fn (Address $to): string => $to->getAddress(), $message->getTo()));
    }

    /**
     * Asks for the change from the security page, and returns the path of the link the email to
     * the new address carries.
     */
    private function ask(string $newEmail): string
    {
        $this->client->submitForm('Send the link', ['email_change[new_email]' => $newEmail, 'email_change[password]' => self::PASSWORD]);
        self::assertResponseRedirects('/account/security#email', 303);
        // The link to the new address, and a notice to the old one.
        self::assertEmailCount(2);
        $message = self::getMailerMessage(0);
        self::assertInstanceOf(Email::class, $message);
        self::assertSame([self::NEW_EMAIL], self::recipients(0));
        self::assertSame([self::EMAIL], self::recipients(1));
        if (1 !== preg_match('~https?://\S+(/email/change/[A-Za-z0-9_-]{43})~', (string) $message->getTextBody(), $match)) {
            self::fail('The email carries no link.');
        }
        $this->client->followRedirect();

        return $match[1];
    }

    private function workspace(): Workspace
    {
        return self::getContainer()->get(Workspaces::class)->bySlug('default') ?? throw new \LogicException('No default workspace.');
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function within(callable $work): mixed
    {
        return self::getContainer()->get(WorkspaceSessions::class)->within($this->workspace(), $work);
    }
}
