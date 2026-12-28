<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Portal;

use App\Module\Access\Contract\Permissions;
use App\Module\Metadata\Application\Command\CreateFieldCommand;
use App\Module\Metadata\Application\Handler\CreateFieldHandler;
use App\Module\Portal\Application\PortalAccess;
use App\Module\Portal\Application\PortalObjects;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Tests\Support\CreatesPortalCustomers;
use App\Tests\Support\SignsIn;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The portals' firewall: each portal object's identities sign in to its portal and to nothing
 * else, the members never to any; the login fields, a password an admin gave and its forced
 * change, the forgotten password and the links.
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
        self::assertResponseRedirects('/portal/customer');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.md-login__card', 'mario@example.com');

        // The back office is the main firewall's: the portal's session opens nothing there.
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');

        $this->client->request('GET', '/portal/customer/logout');
        $this->client->request('GET', '/portal/customer');
        self::assertResponseRedirects('/portal/customer/login');
    }

    public function testAMemberNeverSignsInToThePortal(): void
    {
        self::signIn($this->client, 'anna@example.com', [Permissions::SUPER_ADMIN_ROLE]);
        $this->client->request('GET', '/portal/customer');
        self::assertResponseRedirects('/portal/customer/login');

        $this->client->getCookieJar()->clear();
        $this->signInToThePortal('anna@example.com', self::PASSWORD);
        self::assertResponseRedirects('/portal/customer/login');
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
            self::assertResponseRedirects('/portal/customer/login', null, $email);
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

        $this->client->request('GET', '/portal/customer');
        self::assertResponseRedirects('/portal/customer/login');
    }

    public function testAForgottenPasswordIsChosenAgainByALinkThatWorksOnce(): void
    {
        $this->activeIdentity('mario@example.com');

        $this->client->request('GET', '/portal/customer/login');
        $this->client->clickLink('Forgot your password?');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Send the link', ['portal_password_forgot[email]' => 'mario@example.com']);
        self::assertResponseRedirects('/portal/customer/login', 303);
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
        self::assertResponseRedirects('/portal/customer/login', 303);

        $this->client->request('GET', '/portal/link/'.$token);
        self::assertResponseStatusCodeSame(404);

        $this->signInToThePortal('mario@example.com', 'another portal passphrase');
        self::assertResponseRedirects('/portal/customer');
    }

    public function testTheSameAnswerForAnAddressWithNoAccess(): void
    {
        $this->client->request('GET', '/portal/customer/password/forgot');
        $this->client->submitForm('Send the link', ['portal_password_forgot[email]' => 'nobody@example.com']);

        self::assertResponseRedirects('/portal/customer/login', 303);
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
        self::assertResponseRedirects('/portal/customer/login', 303);

        $this->signInToThePortal('bea@example.com', self::PORTAL_PASSWORD);
        self::assertResponseRedirects('/portal/customer');
    }

    public function testEachPortalObjectHasItsOwnPortal(): void
    {
        $container = self::getContainer();
        self::createEmployees($container);
        // The same address in two portals: two identities, two passwords.
        $this->activeIdentity('mario@example.com');
        $this->activeIdentity('mario@example.com', 'employee', self::createEmployee($container, 'mario@example.com'));
        $employee = $container->get(PortalAccess::class)->byEmail('employee', 'mario@example.com') ?? throw new \LogicException('No identity.');
        $container->get(PortalAccess::class)->changePassword($employee, self::PORTAL_PASSWORD, 'an employee passphrase');

        $this->client->request('GET', '/portal/login');
        self::assertSelectorExists('a[href="/portal/customer/login"]');
        self::assertSelectorExists('a[href="/portal/employee/login"]');

        $this->signInToThePortal('mario@example.com', 'an employee passphrase');
        self::assertResponseRedirects('/portal/customer/login');
        $this->signInToThePortal('mario@example.com', self::PORTAL_PASSWORD);
        self::assertResponseRedirects('/portal/customer');

        // Signed in to the customers' portal: the employees' sees no one signed in.
        $this->client->request('GET', '/portal/employee');
        self::assertResponseRedirects('/portal/employee/login', 303);
        // Nor with the path encoded, which the router and the firewall decode.
        $this->client->request('GET', '/%70ortal/employee');
        self::assertResponseRedirects('/portal/employee/login', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-login__card', 'You are signed in to another portal, Customers');

        $this->signInToThePortal('mario@example.com', 'an employee passphrase', 'employee');
        self::assertResponseRedirects('/portal/employee');
        $this->client->request('GET', '/portal/customer');
        self::assertResponseRedirects('/portal/customer/login', 303);
    }

    public function testSignsInWithALoginFieldButNotWithAValueTwoRecordsShare(): void
    {
        $container = self::getContainer();
        $container->get(CreateFieldHandler::class)(new CreateFieldCommand('customer', 'tax_code', 'text', 'Tax code', isUnique: true));
        $container->get(CreateFieldHandler::class)(new CreateFieldCommand('customer', 'username', 'text', 'Username', isUnique: true));
        $container->get(PortalObjects::class)->enable('customer', 'email', ['username', 'tax_code', 'email']);
        $records = $container->get(RecordManagerInterface::class);
        $mario = $records->create(new RecordInput('customer', ['name' => 'Mario', 'email' => 'mario@example.com', 'tax_code' => 'RSSMRA80A01H501U', 'username' => 'mario']))->id;
        $bea = $records->create(new RecordInput('customer', ['name' => 'Bea', 'email' => 'bea@example.com', 'tax_code' => 'BNCBEA85B41F205X', 'username' => 'RSSMRA80A01H501U']))->id;
        $this->activeIdentity('mario@example.com', 'customer', $mario);
        $this->activeIdentity('bea@example.com', 'customer', $bea);

        $this->client->request('GET', '/portal/customer/login');
        self::assertSelectorTextContains('label[for="login"]', 'Username, Tax code or Email');
        foreach (['mario', 'MARIO@example.com', ' BNCBEA85B41F205X '] as $login) {
            $this->client->getCookieJar()->clear();
            $this->signInToThePortal($login, self::PORTAL_PASSWORD);
            self::assertResponseRedirects('/portal/customer', null, $login);
        }
        // Mario's tax code is Bea's username: whom it names is not guessed.
        $this->client->getCookieJar()->clear();
        $this->signInToThePortal('RSSMRA80A01H501U', self::PORTAL_PASSWORD);
        self::assertResponseRedirects('/portal/customer/login');
    }

    public function testAPasswordAnAdminGaveIsChangedBeforeAnythingElse(): void
    {
        $container = self::getContainer();
        $container->get(PortalAccess::class)->give('customer', self::createCustomer($container, 'Mario', 'mario@example.com'), 'a password given');
        self::assertEmailCount(0);

        $this->signInToThePortal('mario@example.com', 'a password given');
        $this->client->followRedirect();
        self::assertResponseRedirects('/portal/customer/password/change', 303);
        $this->client->request('GET', '/%70ortal/customer');
        self::assertResponseRedirects('/portal/customer/password/change', 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'Choose your password');

        $this->client->submitForm('Save my password', [
            'portal_password_change[current]' => 'a wrong password',
            'portal_password_change[new][first]' => self::PORTAL_PASSWORD,
            'portal_password_change[new][second]' => self::PORTAL_PASSWORD,
        ]);
        self::assertResponseStatusCodeSame(422);
        $this->client->submitForm('Save my password', [
            'portal_password_change[current]' => 'a password given',
            'portal_password_change[new][first]' => self::PORTAL_PASSWORD,
            'portal_password_change[new][second]' => self::PORTAL_PASSWORD,
        ]);
        // Signed in again with the new password: the change ended every session.
        self::assertResponseRedirects('/portal/customer', 303);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertFalse($container->get(PortalAccess::class)->byEmail('customer', 'mario@example.com')?->isPasswordChangeRequired());
    }

    /**
     * @return string the identity's id
     */
    private function activeIdentity(string $email, string $object = 'customer', ?string $recordId = null): string
    {
        $container = self::getContainer();
        // Its invitation is the only mail counted: the one choosePortalPassword() reads.
        $container->get('mailer.message_logger_listener')->reset();
        $identity = $container->get(PortalAccess::class)->give($object, $recordId ?? self::createCustomer($container, 'Someone', $email));
        self::choosePortalPassword($container, self::getMailerMessage(), self::PORTAL_PASSWORD);
        $container->get('mailer.message_logger_listener')->reset();

        return $identity->id->toRfc4122();
    }

    private function signInToThePortal(string $login, string $password, string $object = 'customer'): void
    {
        $this->client->request('GET', '/portal/'.$object.'/login');
        $this->client->submitForm('Sign in', ['login' => $login, 'password' => $password]);
    }

    private function clearLimits(): void
    {
        $limits = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $limits);
        $limits->clear();
    }
}
