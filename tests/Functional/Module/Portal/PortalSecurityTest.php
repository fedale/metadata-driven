<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Portal;

use App\Module\Access\Contract\Permissions;
use App\Module\Portal\Application\PortalAccess;
use App\Tests\Support\CreatesPortalCustomers;
use App\Tests\Support\SignsIn;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The portal's firewall: its identities sign in to it and to nothing else, the members never to
 * it; its forgotten password and its links.
 */
final class PortalSecurityTest extends WebTestCase
{
    use CreatesPortalCustomers;
    use SignsIn;

    private const string PORTAL_PASSWORD = 'a portal passphrase';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Stateless CSRF protection accepts same-origin requests.
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $this->clearLimits();
        self::createCustomers(self::getContainer());
    }

    protected function tearDown(): void
    {
        $this->clearLimits();
        parent::tearDown();
    }

    public function testAPortalIdentitySignsInToThePortalOnly(): void
    {
        $this->activeIdentity('mario@example.com');

        $this->signInToThePortal('Mario@Example.com', self::PORTAL_PASSWORD);
        self::assertResponseRedirects('/portal');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.md-login__card', 'mario@example.com');

        // The back office is the main firewall's: the portal's session opens nothing there.
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');

        $this->client->request('GET', '/portal/logout');
        $this->client->request('GET', '/portal');
        self::assertResponseRedirects('/portal/login');
    }

    public function testAMemberNeverSignsInToThePortal(): void
    {
        self::signIn($this->client, 'anna@example.com', [Permissions::SUPER_ADMIN_ROLE]);
        $this->client->request('GET', '/portal');
        self::assertResponseRedirects('/portal/login');

        $this->client->getCookieJar()->clear();
        $this->signInToThePortal('anna@example.com', self::PASSWORD);
        self::assertResponseRedirects('/portal/login');
        $this->client->followRedirect();
        self::assertSelectorExists('.md-login__card .md-flash--error');
    }

    public function testAPortalIdentityNeverLendsAMembersRoles(): void
    {
        // A member and a portal identity with the same address: the identity's user is
        // "portal:<id>", whose roles are none of the member's.
        self::signIn($this->client, 'shared@example.com', [Permissions::SUPER_ADMIN_ROLE]);
        $this->client->getCookieJar()->clear();
        $this->activeIdentity('shared@example.com');

        $this->signInToThePortal('shared@example.com', self::PORTAL_PASSWORD);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/admin');
        self::assertResponseRedirects('/login');
    }

    public function testInvitedAndDeactivatedIdentitiesCannotSignIn(): void
    {
        $container = self::getContainer();
        $access = $container->get(PortalAccess::class);
        $access->give('customer', self::createCustomer($container, 'Invited', 'invited@example.com'));
        $deactivated = $this->activeIdentity('gone@example.com');
        $access->deactivate($access->find($deactivated) ?? throw new \LogicException('No identity.'));

        foreach (['invited@example.com', 'gone@example.com'] as $email) {
            $this->signInToThePortal($email, self::PORTAL_PASSWORD);
            self::assertResponseRedirects('/portal/login', null, $email);
        }
    }

    public function testDeactivatingSignsTheSessionOut(): void
    {
        $id = $this->activeIdentity('mario@example.com');
        $this->signInToThePortal('mario@example.com', self::PORTAL_PASSWORD);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $access = self::getContainer()->get(PortalAccess::class);
        $access->deactivate($access->find($id) ?? throw new \LogicException('No identity.'));

        $this->client->request('GET', '/portal');
        self::assertResponseRedirects('/portal/login');
    }

    public function testAForgottenPasswordIsChosenAgainByALinkThatWorksOnce(): void
    {
        $this->activeIdentity('mario@example.com');

        $this->client->request('GET', '/portal/login');
        $this->client->clickLink('Forgot your password?');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Send the link', ['portal_password_forgot[email]' => 'mario@example.com']);
        self::assertResponseRedirects('/portal/login', 303);
        self::assertEmailCount(1);
        $token = self::portalToken(self::getMailerMessage());

        $this->client->request('GET', '/portal/link/'.$token);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
        self::assertSelectorTextContains('h1', 'Choose a new password');
        $this->client->submitForm('Save the password', [
            'portal_password[password][first]' => 'another portal passphrase',
            'portal_password[password][second]' => 'another portal passphrase',
        ]);
        self::assertResponseRedirects('/portal/login', 303);

        $this->client->request('GET', '/portal/link/'.$token);
        self::assertResponseStatusCodeSame(404);

        $this->signInToThePortal('mario@example.com', 'another portal passphrase');
        self::assertResponseRedirects('/portal');
    }

    public function testTheSameAnswerForAnAddressWithNoAccess(): void
    {
        $this->client->request('GET', '/portal/password/forgot');
        $this->client->submitForm('Send the link', ['portal_password_forgot[email]' => 'nobody@example.com']);

        self::assertResponseRedirects('/portal/login', 303);
        self::assertEmailCount(0);
    }

    public function testTheInvitationsLinkSetsThePassword(): void
    {
        $container = self::getContainer();
        $container->get(PortalAccess::class)->give('customer', self::createCustomer($container, 'Bea', 'bea@example.com'));
        $token = self::portalToken(self::getMailerMessage());

        $this->client->request('GET', '/portal/link/'.$token);
        self::assertSelectorTextContains('h1', 'Choose your password');
        self::assertSelectorTextContains('.md-login__card', 'bea@example.com');
        $this->client->submitForm('Save the password', [
            'portal_password[password][first]' => 'short',
            'portal_password[password][second]' => 'short',
        ]);
        self::assertResponseStatusCodeSame(422);
        $this->client->submitForm('Save the password', [
            'portal_password[password][first]' => self::PORTAL_PASSWORD,
            'portal_password[password][second]' => self::PORTAL_PASSWORD,
        ]);
        self::assertResponseRedirects('/portal/login', 303);

        $this->signInToThePortal('bea@example.com', self::PORTAL_PASSWORD);
        self::assertResponseRedirects('/portal');
    }

    /**
     * @return string the identity's id
     */
    private function activeIdentity(string $email): string
    {
        $container = self::getContainer();
        // Its invitation is the only mail counted: the one choosePortalPassword() reads.
        $container->get('mailer.message_logger_listener')->reset();
        $identity = $container->get(PortalAccess::class)->give('customer', self::createCustomer($container, 'Someone', $email));
        self::choosePortalPassword($container, self::getMailerMessage(), self::PORTAL_PASSWORD);
        $container->get('mailer.message_logger_listener')->reset();

        return $identity->id->toRfc4122();
    }

    private function signInToThePortal(string $email, string $password): void
    {
        $this->client->request('GET', '/portal/login');
        $this->client->submitForm('Sign in', ['email' => $email, 'password' => $password]);
    }

    private function clearLimits(): void
    {
        $limits = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $limits);
        $limits->clear();
    }
}
