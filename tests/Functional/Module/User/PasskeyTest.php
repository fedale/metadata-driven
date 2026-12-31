<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\User;

use App\Module\User\Application\Session\SessionRegistry;
use App\Module\User\Application\TwoFactor\TwoFactorManager;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Domain\Repository\MembershipRepository;
use App\Tests\Support\CreatesWorkspaces;
use App\Tests\Support\SignsIn;
use App\Tests\Support\SoftwarePasskey;
use Doctrine\DBAL\Connection;
use OTPHP\TOTP;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;
use Symfony\Component\Uid\Uuid;

/**
 * Passkeys (docs/access.md): added from the account page with the password, then signing in
 * without it nor the second factor.
 */
final class PasskeyTest extends WebTestCase
{
    use CreatesWorkspaces;
    use SignsIn;

    private KernelBrowser $client;
    private string $email;
    private string $userId;
    private string $host = 'localhost';

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        // An address per test: the throttling outlives the tests' transactions.
        $this->email = 'anna-'.bin2hex(random_bytes(4)).'@example.com';
        $this->userId = self::getContainer()->get(UserManagerInterface::class)->createUser($this->email, self::PASSWORD, 'Ada', 'Lovelace');
    }

    protected function tearDown(): void
    {
        $_ENV['WORKSPACE_BASE_HOST'] = $_SERVER['WORKSPACE_BASE_HOST'] = 'localhost';
        parent::tearDown();
    }

    public function testAddsOneFromTheAccountPageThenSignsInWithIt(): void
    {
        $passkey = $this->addedPasskey('My laptop');
        $this->client->request('GET', '/account/security');
        self::assertSelectorTextContains('#passkeys', 'My laptop');
        self::assertSelectorTextContains('#passkeys', 'never used');

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/login');
        self::assertSelectorExists('[data-action="passkey#signIn"]');
        $this->signInWith($passkey);
        self::assertResponseRedirects('/', 302);
        self::assertTrue($this->isSignedIn());
        self::assertCount(2, self::getContainer()->get(SessionRegistry::class)->activeFor($this->userId, new \DateTimeImmutable()), 'The password\'s session, and one of its own.');

        $this->client->request('GET', '/account/security');
        self::assertSelectorTextContains('#passkeys', 'last used on');
    }

    public function testItNeedsNoCodeWithTwoFactorAuthenticationOn(): void
    {
        $passkey = $this->addedPasskey();
        $this->turnTwoFactorOn();
        $this->client->getCookieJar()->clear();

        $this->signInWith($passkey);
        self::assertTrue($this->isSignedIn());

        // The password still asks for it.
        $this->client->getCookieJar()->clear();
        $this->signInWithPassword();
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/2fa', 302);
    }

    public function testAddingAsksForThePassword(): void
    {
        $this->signInWithPassword();
        $this->client->request('POST', '/account/passkeys/options', ['_token' => 'csrf-token', 'password' => 'not the password']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('This is not the password of the account.', (string) $this->client->getResponse()->getContent());

        // Without the options the password gives, an answer adds nothing.
        $passkey = new SoftwarePasskey();
        $this->post('/account/passkeys', ['name' => 'Forged', 'credential' => $passkey->create(['rp' => ['id' => 'localhost'], 'user' => ['id' => 'x'], 'challenge' => 'x'])]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--error', 'took too long');
        self::assertSelectorTextContains('#passkeys', 'No passkey yet.');
    }

    public function testKeepMeSignedInWorksWithIt(): void
    {
        $passkey = $this->addedPasskey();
        $this->client->getCookieJar()->clear();

        $this->signInWith($passkey, ['_remember_me' => 'on']);
        self::assertNotNull($this->client->getCookieJar()->get('REMEMBERME'));

        $this->client->getCookieJar()->clear();
        $this->signInWith($passkey);
        self::assertNull($this->client->getCookieJar()->get('REMEMBERME'));
    }

    public function testAnAnswerIsUsedOnce(): void
    {
        $passkey = $this->addedPasskey();
        $this->client->getCookieJar()->clear();

        $answer = $passkey->sign($this->signInOptions());
        $this->post('/login/passkey', ['credential' => $answer], '_csrf_token', 'csrf-token');
        self::assertTrue($this->isSignedIn());

        // Replayed in another browser, for other options.
        $this->client->getCookieJar()->clear();
        $this->signInOptions();
        $this->post('/login/passkey', ['credential' => $answer], '_csrf_token', 'csrf-token');
        $this->assertRefused();
        // And without options at all.
        $this->post('/login/passkey', ['credential' => $answer], '_csrf_token', 'csrf-token');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--error', 'took too long');
    }

    public function testRefusesAnAnswerMadeElsewhereOrWithoutVerifyingTheUser(): void
    {
        $passkey = $this->addedPasskey();
        $this->client->getCookieJar()->clear();

        $passkey->origin = 'http://evil.localhost';
        $this->signInWith($passkey);
        $this->assertRefused();

        $passkey->origin = 'http://localhost';
        $passkey->verifiesUser = false;
        $this->signInWith($passkey);
        $this->assertRefused();

        $passkey->verifiesUser = true;
        // A counter that goes back: a copy of the key.
        $passkey->counter = 10;
        $this->signInWith($passkey);
        self::assertTrue($this->isSignedIn());
        $this->client->getCookieJar()->clear();
        $passkey->counter = 5;
        $this->signInWith($passkey);
        $this->assertRefused();

        $this->signInWith(new SoftwarePasskey());
        $this->assertRefused();
        $this->signInOptions();
        $this->post('/login/passkey', ['credential' => 'not json'], '_csrf_token', 'csrf-token');
        $this->assertRefused();
    }

    public function testRenamesAndRemovesOne(): void
    {
        $passkey = $this->addedPasskey('My laptop');
        $this->client->request('GET', '/account/security');
        $this->client->submitForm('Save', ['name' => 'Work laptop']);
        self::assertSelectorTextContains('#passkeys', 'Work laptop', (string) $this->client->followRedirect()->html());

        // Not by another account.
        $id = self::getContainer()->get(Connection::class)->fetchOne('SELECT id FROM core.app_user_passkey WHERE user_id = ?', [$this->userId]);
        self::assertIsString($id);
        $anna = $this->email;
        $this->email = 'eve-'.bin2hex(random_bytes(4)).'@example.com';
        self::createUser($this->email);
        $this->client->getCookieJar()->clear();
        $this->signInWithPassword();
        $this->post('/account/passkeys/'.$id.'/remove');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--error', 'This passkey is no longer there.');

        $this->email = $anna;
        $this->client->getCookieJar()->clear();
        $this->signInWith($passkey);
        $this->client->request('GET', '/account/security');
        $this->client->submitForm('Remove');
        $this->client->followRedirect();
        self::assertSelectorTextContains('#passkeys', 'No passkey yet.');

        $this->client->getCookieJar()->clear();
        $this->signInWith($passkey);
        $this->assertRefused();
    }

    public function testResettingAForgottenPasswordRemovesThem(): void
    {
        $passkey = $this->addedPasskey();
        $this->client->getCookieJar()->clear();
        $reset = self::getContainer()->get(UserManagerInterface::class)->requestPasswordReset($this->email);
        self::assertNotNull($reset);
        $this->client->request('GET', '/password/reset/'.$reset->token);
        $this->client->submitForm('Save the password', ['password_reset[password][first]' => 'another long password', 'password_reset[password][second]' => 'another long password']);
        self::assertResponseRedirects('/login', 303);

        $this->signInWith($passkey);
        $this->assertRefused();
    }

    public function testAPasswordGivenOnTheCommandLineRemovesThem(): void
    {
        $passkey = $this->addedPasskey();
        $this->client->getCookieJar()->clear();
        self::getContainer()->get(UserManagerInterface::class)->replacePassword($this->email, 'another long password');

        $this->signInWith($passkey);
        $this->assertRefused();
    }

    public function testChangingThePasswordKeepsThemAndSaysSo(): void
    {
        $passkey = $this->addedPasskey();
        $this->client->request('GET', '/account/security');
        $this->client->submit($this->client->getCrawler()->filter('form[name="password"]')->form(), [
            'password[current]' => self::PASSWORD,
            'password[new][first]' => 'another long password',
            'password[new][second]' => 'another long password',
        ]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--warning', 'Your passkeys still sign you in');

        $this->client->getCookieJar()->clear();
        $this->signInWith($passkey);
        self::assertTrue($this->isSignedIn());
    }

    public function testAnEmailTellsOfANewOne(): void
    {
        $this->signInWithPassword();
        $this->client->request('POST', '/account/passkeys/options', ['_token' => 'csrf-token', 'password' => self::PASSWORD]);
        $this->post('/account/passkeys', ['name' => 'My laptop', 'credential' => (new SoftwarePasskey())->create($this->json())]);

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertEmailAddressContains($email, 'To', $this->email);
        self::assertEmailTextBodyContains($email, 'The passkey "My laptop" was added');
        self::assertEmailTextBodyContains($email, 'http://localhost/account/security#passkeys');
    }

    public function testADeactivatedAccountDoesNotSignIn(): void
    {
        $passkey = $this->addedPasskey();
        $this->client->getCookieJar()->clear();
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE core.app_user SET is_active = false WHERE id = ?', [$this->userId]);

        $this->signInWith($passkey);
        self::assertFalse($this->isSignedIn());
    }

    public function testWorksInTheWorkspacesTheAccountIsAMemberOf(): void
    {
        $this->useBaseHost('app.localhost');
        $passkey = $this->addedPasskey();
        $workspace = self::createWorkspace(self::getContainer(), 'acme', 'Acme');
        $this->client->getCookieJar()->clear();
        $this->on('acme.app.localhost');
        $passkey->origin = 'http://acme.app.localhost';

        $this->signInWith($passkey);
        self::assertFalse($this->isSignedIn(), 'No member of it.');

        self::getContainer()->get(MembershipRepository::class)->add($workspace->id, Uuid::fromString($this->userId));
        $this->signInWith($passkey);
        self::assertTrue($this->isSignedIn());
    }

    public function testASystemAdminSignsInToTheConsole(): void
    {
        self::getContainer()->get(UserManagerInterface::class)->setSystemAdmin($this->email, true);
        $this->useBaseHost('app.localhost');
        $passkey = $this->addedPasskey();
        $this->client->getCookieJar()->clear();
        $this->on('console.app.localhost');
        $passkey->origin = 'http://console.app.localhost';

        $this->signInWith($passkey);
        $this->client->request('GET', '/console');
        self::assertResponseIsSuccessful();
        // Its account page has no passkeys to manage: the console serves none of their routes.
        $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('#passkeys');
    }

    /**
     * The browsers refuse "localhost" as the relying party of a host under it.
     */
    public function testTheHostsUnderABaseHostOfOneLabelHaveNone(): void
    {
        $this->on('console.localhost');
        $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-controller="passkey"]');
    }

    public function testAHostOutsideTheBaseHostHasNone(): void
    {
        $this->on('elsewhere.example');
        $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-controller="passkey"]');
        $this->client->request('POST', '/login/passkey/options');
        self::assertResponseStatusCodeSame(404);

        $this->signInWithPassword();
        $this->client->request('GET', '/account/security');
        self::assertSelectorTextContains('#passkeys', 'Passkeys cannot be added at this address');
        $this->client->request('POST', '/account/passkeys/options', ['_token' => 'csrf-token', 'password' => self::PASSWORD]);
        self::assertResponseStatusCodeSame(422);
    }

    public function testWithOneSessionPerAccountItConfirmsAndStillAsksForNoCode(): void
    {
        $_ENV['SECURITY_SINGLE_SESSION'] = $_SERVER['SECURITY_SINGLE_SESSION'] = '1';
        try {
            // Signed in there, and it goes on.
            $passkey = $this->addedPasskey();
            $this->turnTwoFactorOn();
            $first = $this->client->getCookieJar()->all();

            $this->client->getCookieJar()->clear();
            $this->signInWith($passkey);
            self::assertResponseRedirects('/login', 302);
            $this->client->followRedirect();
            self::assertSelectorTextContains('dialog.md-dialog', 'Sign out your other sessions?');
            $this->client->submitForm('Sign in here');
            self::assertResponseRedirects('/', 302);
            self::assertTrue($this->isSignedIn());

            $this->client->getCookieJar()->clear();
            foreach ($first as $cookie) {
                $this->client->getCookieJar()->set($cookie);
            }
            self::assertFalse($this->isSignedIn());
        } finally {
            $_ENV['SECURITY_SINGLE_SESSION'] = $_SERVER['SECURITY_SINGLE_SESSION'] = '0';
        }
    }

    /**
     * Signed in with the password, a passkey added.
     */
    private function addedPasskey(string $name = 'A passkey'): SoftwarePasskey
    {
        $this->signInWithPassword();
        $this->client->request('POST', '/account/passkeys/options', ['_token' => 'csrf-token', 'password' => self::PASSWORD]);
        self::assertResponseIsSuccessful();
        $passkey = new SoftwarePasskey('http://'.$this->host);
        $this->post('/account/passkeys', ['name' => $name, 'credential' => $passkey->create($this->json())]);
        self::assertResponseRedirects('/account/security#passkeys', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'The passkey is added');

        return $passkey;
    }

    /**
     * @param array<string, string> $fields
     */
    private function signInWith(SoftwarePasskey $passkey, array $fields = []): void
    {
        $answer = $passkey->sign($this->signInOptions());
        $this->post('/login/passkey', $fields + ['credential' => $answer], '_csrf_token', 'csrf-token');
    }

    /**
     * @return array<mixed>
     */
    private function signInOptions(): array
    {
        $this->client->request('POST', '/login/passkey/options');
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    private function assertRefused(): void
    {
        self::assertResponseRedirects('/login', 302);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--error', 'This passkey is not recognized');
        self::assertFalse($this->isSignedIn());
    }

    /**
     * @param array<string, string> $fields
     */
    private function post(string $path, array $fields = [], string $tokenField = '_token', string $token = 'csrf-token'): void
    {
        $this->client->request('POST', $path, $fields + [$tokenField => $token]);
    }

    /**
     * @return array<mixed>
     */
    private function json(): array
    {
        $json = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($json);

        return $json;
    }

    /**
     * Another WORKSPACE_BASE_HOST from now on, and a browser on it.
     */
    private function useBaseHost(string $host): void
    {
        $_ENV['WORKSPACE_BASE_HOST'] = $_SERVER['WORKSPACE_BASE_HOST'] = $host;
        self::ensureKernelShutdown();
        $this->client = self::createClient();
        $this->on($host);
    }

    private function on(string $host): void
    {
        $this->host = $host;
        $this->client->setServerParameter('HTTP_HOST', $host);
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://'.$host);
    }

    private function turnTwoFactorOn(): void
    {
        $twoFactor = self::getContainer()->get(TwoFactorManager::class);
        $secret = $twoFactor->newSecret();
        $session = self::getContainer()->get(Connection::class)->fetchOne('SELECT id FROM core.app_user_session WHERE user_id = ? AND revoked_at IS NULL', [$this->userId]);
        $code = '' !== $secret ? TOTP::createFromSecret($secret)->now() : '';
        $twoFactor->enable($this->email, self::PASSWORD, $secret, $code, \is_string($session) ? $session : null);
    }

    private function signInWithPassword(): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['email' => $this->email, 'password' => self::PASSWORD]);
    }

    private function isSignedIn(): bool
    {
        $this->client->request('GET', '/account');

        return $this->client->getResponse()->isSuccessful();
    }
}
