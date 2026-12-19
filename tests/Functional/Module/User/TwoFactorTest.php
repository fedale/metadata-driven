<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\User;

use App\Module\User\Application\Session\SessionRegistry;
use App\Module\User\Application\TwoFactor\TwoFactorManager;
use App\Module\User\Contract\UserManagerInterface;
use App\Tests\Support\SignsIn;
use Doctrine\DBAL\Connection;
use OTPHP\TOTP;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Two-factor authentication (docs/access.md): turned on from the account page with a first code of
 * the app, then asked for at every sign-in after the password; backup codes, trusted devices,
 * turning it off.
 */
final class TwoFactorTest extends WebTestCase
{
    use SignsIn;

    private KernelBrowser $client;
    private string $email;
    private string $userId;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        // An address per test: the codes' throttling outlives the tests' transactions.
        $this->email = 'anna-'.bin2hex(random_bytes(4)).'@example.com';
        $this->userId = self::getContainer()->get(UserManagerInterface::class)->createUser($this->email, self::PASSWORD, 'Ada', 'Lovelace');
    }

    public function testTurnsItOnFromTheAccountPage(): void
    {
        $this->signInWithPassword();
        $this->client->request('GET', '/account/security');
        $this->client->clickLink('Turn on two-factor authentication');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.md-two-factor-setup__qr img[src^="data:image/svg+xml"]');
        $secret = str_replace(' ', '', $this->client->getCrawler()->filter('.md-two-factor-setup__secret')->text());

        // A wrong code first: still off.
        $this->client->submitForm('Turn on', ['password' => self::PASSWORD, 'code' => '000000' === $this->code($secret) ? '111111' : '000000']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.md-flash--error', 'This is not the code your app shows now');
        self::assertSame($secret, str_replace(' ', '', $this->client->getCrawler()->filter('.md-two-factor-setup__secret')->text()), 'The same key.');

        $this->client->submitForm('Turn on', ['password' => self::PASSWORD, 'code' => $this->code($secret)]);
        self::assertResponseIsSuccessful();
        self::assertCount(10, $this->client->getCrawler()->filter('.md-backup-codes li'));

        $this->client->request('GET', '/account/security');
        self::assertSelectorTextContains('#two-factor', 'On since');
        self::assertSelectorTextContains('#two-factor', '10 backup codes left');
        // The key is kept encrypted, never in clear.
        $stored = self::getContainer()->get(Connection::class)->fetchOne('SELECT totp_secret FROM core.app_user WHERE email = ?', [$this->email]);
        self::assertIsString($stored);
        self::assertStringNotContainsString($secret, $stored);
    }

    public function testTurningItOnAsksForThePasswordAndSignsTheOtherSessionsOut(): void
    {
        // Another browser signed in with the password alone, "keep me signed in" too.
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['email' => $this->email, 'password' => self::PASSWORD, '_remember_me' => true]);
        $other = $this->client->getCookieJar()->all();

        $this->client->getCookieJar()->clear();
        $this->signInWithPassword();
        $this->client->request('GET', '/account/2fa/setup');
        $secret = str_replace(' ', '', $this->client->getCrawler()->filter('.md-two-factor-setup__secret')->text());
        $this->client->submitForm('Turn on', ['password' => 'not the password', 'code' => $this->code($secret)]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.md-flash--error', 'This is not the password of the account.');

        $this->client->submitForm('Turn on', ['password' => self::PASSWORD, 'code' => $this->code($secret)]);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->isSignedIn(), 'This session goes on.');

        // The other one is signed out, and its cookie no longer signs it in.
        $this->client->getCookieJar()->clear();
        foreach ($other as $cookie) {
            $this->client->getCookieJar()->set($cookie);
        }
        self::assertFalse($this->isSignedIn());
        $this->client->getCookieJar()->clear();
        foreach ($other as $cookie) {
            if ('REMEMBERME' === $cookie->getName()) {
                $this->client->getCookieJar()->set($cookie);
            }
        }
        self::assertFalse($this->isSignedIn());
    }

    public function testASignInAsksForTheCodeAfterThePassword(): void
    {
        $secret = $this->enable();

        $this->signInWithPassword();
        // Nothing is open before the code, nor is the session registered.
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/2fa', 302);
        self::assertSame([], $this->sessions());

        $this->client->request('GET', '/2fa');
        $this->client->submitForm('Verify', ['_auth_code' => '000000' === $this->code($secret) ? '111111' : '000000']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--error', 'This code is not right');

        $this->client->submitForm('Verify', ['_auth_code' => $this->code($secret)]);
        self::assertResponseRedirects('/', 302);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->sessions());
    }

    public function testABackupCodeSignsInOnce(): void
    {
        $this->enable($codes);

        $this->signInWithPassword();
        $this->client->request('GET', '/2fa');
        $this->client->submitForm('Verify', ['_auth_code' => strtoupper($codes[3])]);
        self::assertResponseRedirects('/', 302);
        $this->client->request('GET', '/account/security');
        self::assertSelectorTextContains('#two-factor', '9 backup codes left');

        $this->client->clickLink('Sign out');
        $this->signInWithPassword();
        $this->client->request('GET', '/2fa');
        $this->client->submitForm('Verify', ['_auth_code' => $codes[3]]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--error', 'This code is not right');
    }

    public function testATrustedDeviceSkipsTheCodeUntilForgotten(): void
    {
        $secret = $this->enable();
        $this->signInWithPassword();
        $this->client->request('GET', '/2fa');
        $this->client->submitForm('Verify', ['_auth_code' => $this->code($secret), '_trusted' => true]);
        self::assertResponseRedirects('/', 302);
        $trusted = $this->client->getCookieJar()->get('md_trusted_device');
        self::assertInstanceOf(Cookie::class, $trusted);

        $this->client->followRedirect();
        $this->client->clickLink('Sign out');
        $this->signInWithPassword();
        self::assertTrue($this->isSignedIn(), 'No code on a trusted device.');

        $this->client->request('GET', '/account/security');
        $this->client->submitForm('Forget them all');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'The trusted devices are forgotten');
        $this->client->clickLink('Sign out');
        $this->client->getCookieJar()->set($trusted);
        $this->signInWithPassword();
        self::assertFalse($this->isSignedIn());
    }

    public function testKeepMeSignedInWaitsForTheCodeThenSkipsIt(): void
    {
        $secret = $this->enable();
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['email' => $this->email, 'password' => self::PASSWORD, '_remember_me' => true]);
        self::assertNull($this->client->getCookieJar()->get('REMEMBERME'), 'No cookie before the code.');

        $this->client->request('GET', '/2fa');
        $this->client->submitForm('Verify', ['_auth_code' => $this->code($secret)]);
        $rememberMe = $this->client->getCookieJar()->get('REMEMBERME');
        self::assertInstanceOf(Cookie::class, $rememberMe);

        // The cookie alone signs in, without a code.
        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set($rememberMe);
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
    }

    public function testSavingTheNameAsksForNoCodeAgain(): void
    {
        $secret = $this->enable();
        $this->signInWithPassword();
        $this->client->request('GET', '/2fa');
        $this->client->submitForm('Verify', ['_auth_code' => $this->code($secret)]);

        $this->client->request('GET', '/account');
        $this->client->submitForm('Save profile', ['profile[first_name]' => 'Augusta', 'profile[last_name]' => 'King']);
        self::assertResponseRedirects('/account', 303);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testTooManyCodesWait(): void
    {
        $secret = $this->enable();
        $this->signInWithPassword();
        $wrong = '000000' === $this->code($secret) ? '111111' : '000000';
        for ($i = 0; $i < 5; ++$i) {
            $this->client->request('GET', '/2fa');
            $this->client->submitForm('Verify', ['_auth_code' => $wrong]);
        }

        $this->client->request('GET', '/2fa');
        $this->client->submitForm('Verify', ['_auth_code' => $this->code($secret)]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--error', 'Too many codes tried');
    }

    public function testTurningItOffAsksForThePassword(): void
    {
        $secret = $this->enable();
        $this->signInWithPassword();
        $this->client->request('GET', '/2fa');
        $this->client->submitForm('Verify', ['_auth_code' => $this->code($secret)]);

        $this->client->request('GET', '/account/security');
        // In a dialog, opened by a button of its own (confirm-dialog), as are new backup codes.
        foreach (['disable', 'backup_codes'] as $route) {
            $action = self::getContainer()->get('router')->generate('app_account_2fa_'.$route);
            self::assertSelectorExists(\sprintf('#two-factor .md-confirm dialog form[action="%s"] input[type="password"][name="password"]', $action));
        }
        self::assertSelectorCount(2, '#two-factor .md-confirm > button[data-action="confirm-dialog#open"]');
        $this->client->submitForm('Turn it off', ['password' => 'not the password']);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--error', 'This is not the password of the account.');
        self::assertSelectorTextContains('#two-factor', 'On since');

        $this->client->submitForm('Turn it off', ['password' => self::PASSWORD]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'Two-factor authentication is off.');
        $this->client->clickLink('Sign out');
        $this->signInWithPassword();
        self::assertTrue($this->isSignedIn());
    }

    public function testWithOneSessionPerAccountTheCodeComesAfterTheConfirmation(): void
    {
        $_ENV['SECURITY_SINGLE_SESSION'] = $_SERVER['SECURITY_SINGLE_SESSION'] = '1';
        try {
            $secret = $this->enable($codes);
            $this->signInWithPassword();
            $this->client->request('GET', '/2fa');
            $this->client->submitForm('Verify', ['_auth_code' => $this->code($secret)]);
            $first = $this->client->getCookieJar()->all();

            // Another browser: the password, the dialog, then the code.
            $this->client->getCookieJar()->clear();
            $this->signInWithPassword();
            self::assertResponseRedirects('/login', 302);
            $this->client->followRedirect();
            $this->client->submitForm('Sign in here');
            $this->client->request('GET', '/');
            self::assertResponseRedirects('/2fa', 302);
            self::assertCount(1, $this->sessions(), 'The first browser is still signed in before the code.');

            $this->client->request('GET', '/2fa');
            // A backup code: the app's code given above may not be given twice.
            $this->client->submitForm('Verify', ['_auth_code' => $codes[0]]);
            self::assertTrue($this->isSignedIn());

            $this->client->getCookieJar()->clear();
            foreach ($first as $cookie) {
                $this->client->getCookieJar()->set($cookie);
            }
            self::assertFalse($this->isSignedIn(), 'The first browser is signed out.');
        } finally {
            $_ENV['SECURITY_SINGLE_SESSION'] = $_SERVER['SECURITY_SINGLE_SESSION'] = '0';
        }
    }

    /**
     * The console has its own host, which serves only the paths it lists: the code's page and the
     * confirmation of one session per account are among them.
     */
    public function testASystemAdminGivesTheCodeOnTheConsole(): void
    {
        self::getContainer()->get(UserManagerInterface::class)->setSystemAdmin($this->email, true);
        $secret = $this->enable();
        $this->client->setServerParameter('HTTP_HOST', 'console.localhost');

        $this->signInWithPassword();
        $this->client->request('GET', '/console');
        self::assertResponseRedirects('/2fa', 302);
        $this->client->request('GET', '/2fa');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Verify', ['_auth_code' => $this->code($secret)]);
        $this->client->request('GET', '/console');
        self::assertResponseIsSuccessful();
    }

    public function testWithOneSessionPerAccountTheConsoleConfirmsThenAsksForTheCode(): void
    {
        $_ENV['SECURITY_SINGLE_SESSION'] = $_SERVER['SECURITY_SINGLE_SESSION'] = '1';
        try {
            self::getContainer()->get(UserManagerInterface::class)->setSystemAdmin($this->email, true);
            $secret = $this->enable($codes);
            // Signed in to a workspace first.
            $this->signInWithPassword();
            $this->client->request('GET', '/2fa');
            $this->client->submitForm('Verify', ['_auth_code' => $this->code($secret)]);

            // Then on the console, in another browser: the dialog, then the code.
            $this->client->getCookieJar()->clear();
            $this->client->setServerParameter('HTTP_HOST', 'console.localhost');
            $this->signInWithPassword();
            self::assertResponseRedirects('/login', 302);
            $this->client->followRedirect();
            $this->client->submitForm('Sign in here');
            $this->client->request('GET', '/console');
            self::assertResponseRedirects('/2fa', 302);
            $this->client->request('GET', '/2fa');
            $this->client->submitForm('Verify', ['_auth_code' => $codes[0]]);
            $this->client->request('GET', '/console');
            self::assertResponseIsSuccessful();
        } finally {
            $_ENV['SECURITY_SINGLE_SESSION'] = $_SERVER['SECURITY_SINGLE_SESSION'] = '0';
        }
    }

    public function testWithoutTheKeyItIsUnavailableAndThePagesWork(): void
    {
        $_ENV['SECURITY_TOTP_KEY'] = $_SERVER['SECURITY_TOTP_KEY'] = '';
        try {
            $this->signInWithPassword();
            self::assertTrue($this->isSignedIn());
            $this->client->request('GET', '/account/security');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('#two-factor', 'not available');
            self::assertSelectorNotExists('#two-factor a[href="/account/2fa/setup"]');

            $this->client->request('GET', '/account/2fa/setup');
            self::assertResponseRedirects('/account/security#two-factor', 303);
        } finally {
            $_ENV['SECURITY_TOTP_KEY'] = $_SERVER['SECURITY_TOTP_KEY'] = 'dGVzdC10b3RwLWtleS10ZXN0LXRvdHAta2V5LTMyYiE=';
        }
    }

    public function testAKeyItCannotReadRefusesTheSignInWithAMessage(): void
    {
        $this->enable();
        // Another key than the one 2FA was turned on with.
        $_ENV['SECURITY_TOTP_KEY'] = $_SERVER['SECURITY_TOTP_KEY'] = base64_encode(str_repeat('o', 32));
        try {
            $this->signInWithPassword();
            self::assertResponseRedirects('/login', 302);
            $this->client->followRedirect();
            self::assertSelectorTextContains('.md-flash--error', 'Two-factor authentication cannot be checked');
            self::assertFalse($this->isSignedIn());

            // A wrong password says only that.
            $this->client->request('GET', '/login');
            $this->client->submitForm('Sign in', ['email' => $this->email, 'password' => 'not the password at all']);
            $this->client->followRedirect();
            self::assertSelectorTextNotContains('.md-flash--error', 'Two-factor');
        } finally {
            $_ENV['SECURITY_TOTP_KEY'] = $_SERVER['SECURITY_TOTP_KEY'] = 'dGVzdC10b3RwLWtleS10ZXN0LXRvdHAta2V5LTMyYiE=';
        }
    }

    public function testASystemAdminTurnsItOffFromTheCommandLine(): void
    {
        $this->enable();

        $command = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('user:2fa:disable'));
        self::assertSame(Command::SUCCESS, $command->execute(['email' => $this->email]));
        self::assertStringContainsString('Two-factor authentication is off', $command->getDisplay());

        $this->signInWithPassword();
        self::assertTrue($this->isSignedIn());
    }

    /**
     * Turns 2FA on for the account, as its page does.
     *
     * @param list<string>|null $codes set to the backup codes
     *
     * @param-out list<string> $codes
     */
    private function enable(?array &$codes = null): string
    {
        $twoFactor = self::getContainer()->get(TwoFactorManager::class);
        $secret = $twoFactor->newSecret();
        $codes = $twoFactor->enable($this->email, self::PASSWORD, $secret, $this->code($secret));

        return $secret;
    }

    private function code(string $secret): string
    {
        return TOTP::createFromSecret('' !== $secret ? $secret : throw new \LogicException('No key.'))->now();
    }

    private function signInWithPassword(): void
    {
        $this->client->request('GET', '/login');
        $this->client->submitForm('Sign in', ['email' => $this->email, 'password' => self::PASSWORD]);
    }

    /**
     * Whether the home page opens: signed in with every factor asked for.
     */
    private function isSignedIn(): bool
    {
        $this->client->request('GET', '/');

        return $this->client->getResponse()->isSuccessful();
    }

    /**
     * @return list<mixed>
     */
    private function sessions(): array
    {
        return self::getContainer()->get(SessionRegistry::class)->activeFor($this->userId, new \DateTimeImmutable());
    }
}
