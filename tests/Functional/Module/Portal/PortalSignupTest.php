<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Portal;

use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\RoleAudience;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Metadata\Application\Command\CreateFieldCommand;
use App\Module\Metadata\Application\Command\CreateObjectCommand;
use App\Module\Metadata\Application\Handler\CreateFieldHandler;
use App\Module\Metadata\Application\Handler\CreateObjectHandler;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\Portal\Application\PortalAccess;
use App\Module\Portal\Application\PortalObjects;
use App\Module\Portal\Application\PortalSignups;
use App\Module\Portal\Domain\Exception\PortalRefused;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\RecordFinderInterface;
use App\Shared\Infrastructure\Workspace\ConfiguredPlans;
use App\Tests\Support\CreatesPortalCustomers;
use App\Tests\Support\SignsIn;
use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mime\Email;

/**
 * A portal's sign-up: strangers fill the portal object's sign-up form and a password, and
 * become one of its records with an identity once they confirm their address; nothing exists
 * before. A taken address gets a mail, not a different page; the domains, the fitness of the
 * form, and who may open the sign-up.
 */
final class PortalSignupTest extends WebTestCase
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
        $container = self::getContainer();
        self::createCustomers($container);
        // The customers' phones, rows of the sign-up form's section.
        $container->get(CreateObjectHandler::class)(new CreateObjectCommand('customer_phone', 'Phone', 'Phones'));
        $field = $container->get(CreateFieldHandler::class);
        $field(new CreateFieldCommand('customer_phone', 'customer', 'relation', 'Customer', isRequired: true, settings: ['target' => 'customer', 'onDelete' => 'cascade', 'inverseName' => 'phones']));
        $field(new CreateFieldCommand('customer_phone', 'number', 'text', 'Number', isRequired: true));
        $container->get(MetadataManagerInterface::class)->saveForm('customer_signup', <<<'YAML'
            label: Sign-up
            object: customer
            fields: [name, email]
            sections:
              - { name: phones, label: Phones, object: customer_phone, via: customer, mode: many }
            YAML);
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_CUSTOMER', 'Customer', [Permissions::record('customer', RecordAction::Read)], RoleAudience::Portal);
    }

    protected function tearDown(): void
    {
        $this->clearLimits();
        parent::tearDown();
    }

    public function testAStrangerSignsUpAndIsMadeARecordOnceTheyConfirm(): void
    {
        $this->openSignup();

        $crawler = $this->client->request('GET', '/portal/customer/login');
        self::assertCount(1, $crawler->filter('a[href="/portal/customer/register"]'));

        $this->signUp('Mario Rossi', 'Mario@Example.com', ['+39 02 1234']);
        self::assertResponseRedirects('/portal/customer/login');
        // Nothing made before the address is confirmed.
        self::assertSame([], $this->customers());

        $token = $this->signupToken();
        $this->client->request('GET', '/portal/customer/register/'.$token);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
        $this->choosePassword(self::PORTAL_PASSWORD);
        self::assertResponseRedirects('/portal/customer');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-login__card', 'mario@example.com');

        $customers = $this->customers();
        self::assertCount(1, $customers);
        self::assertSame('Mario Rossi', $customers[0]['name']);
        self::assertSame('+39 02 1234', self::getContainer()->get(RecordFinderInterface::class)->findReferencing('customer_phone', 'customer', $customers[0]['id'])[0]->get('number'));
        $identity = self::getContainer()->get(PortalAccess::class)->byEmail('customer', 'mario@example.com');
        self::assertNotNull($identity);
        self::assertTrue($identity->maySignIn());
        self::assertNotNull($identity->emailVerifiedAt());
        self::assertSame($customers[0]['id'], $identity->recordId);
        self::assertSame(['ROLE_CUSTOMER'], self::getContainer()->get(PortalAccess::class)->rolesOf($identity));

        // The link works once.
        $this->client->request('GET', '/portal/customer/register/'.$token);
        self::assertResponseStatusCodeSame(404);
    }

    public function testThePlansPortalUsersCloseTheSignUp(): void
    {
        // A plan of one portal user, kept from one request to the next.
        $this->client->disableReboot();
        self::getContainer()->set(ConfiguredPlans::class, new ConfiguredPlans(['small' => ['label' => 'Small', 'portal_users' => 1]], 'small'));
        $this->openSignup();
        $this->signUp('Mario Rossi', 'mario@example.com');
        $token = $this->signupToken();

        // Meanwhile an admin gives the only place away.
        $container = self::getContainer();
        $container->get(PortalAccess::class)->give('customer', self::createCustomer($container, 'Lucia Bianchi', 'lucia@example.com'), self::PORTAL_PASSWORD);

        $this->client->request('GET', '/portal/customer/register/'.$token);
        $this->choosePassword(self::PORTAL_PASSWORD);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.md-login__card', 'Signing up to this portal is closed.');
        self::assertNull($container->get(PortalAccess::class)->byEmail('customer', 'mario@example.com'));

        // No new link mailed either: told closed.
        $container->get('mailer.message_logger_listener')->reset();
        $this->signUp('Anna Verdi', 'anna@example.com');
        self::assertSelectorTextContains('.md-login__card', 'Signing up to this portal is closed.');
        self::assertEmailCount(0);
    }

    public function testAConfirmedSignUpGoesOnWhereTheSignInWasAsked(): void
    {
        $this->openSignup();
        // A page of the portal asks to sign in: its address is kept for afterwards.
        $this->client->request('GET', '/portal/customer/applications');
        self::assertResponseRedirects('/portal/customer/login');

        $this->signUp('Mario Rossi', 'mario@example.com');
        $this->client->request('GET', '/portal/customer/register/'.$this->signupToken());
        $this->choosePassword(self::PORTAL_PASSWORD);
        self::assertResponseRedirects('http://localhost/portal/customer/applications');
    }

    public function testATakenAddressGetsAMailNotAnotherAnswer(): void
    {
        $this->openSignup();
        $container = self::getContainer();
        $container->get(PortalAccess::class)->give('customer', self::createCustomer($container, 'Mario', 'mario@example.com'), self::PORTAL_PASSWORD);
        $container->get('mailer.message_logger_listener')->reset();

        $this->signUp('Someone else', 'mario@example.com');
        self::assertResponseRedirects('/portal/customer/login');
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertSame('You have an account already', $mail->getSubject());
        self::assertStringContainsString('/portal/customer/password/forgot', (string) $mail->getTextBody());
        self::assertStringNotContainsString('/register/', (string) $mail->getTextBody());
        self::assertSame(0, $this->pendingSignups());

        // The page says what it says to a new address.
        $this->client->followRedirect();
        self::assertSelectorTextContains('.md-flash--success', 'open the link we emailed you');
    }

    public function testAnAddressOfAnotherDomainIsRefused(): void
    {
        $this->openSignup(['@ACME.com']);

        $this->signUp('Mario Rossi', 'mario@example.com');
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Only the addresses of acme.com may sign up.', (string) $this->client->getResponse()->getContent());
        self::assertSame(0, $this->pendingSignups());

        $this->signUp('Mario Rossi', 'mario@acme.com');
        self::assertResponseRedirects('/portal/customer/login');
        self::assertSame(1, $this->pendingSignups());
    }

    public function testTheFormsOwnErrorsAreShownAndNothingIsKept(): void
    {
        $this->openSignup();

        // An address that is none: the email field refuses it, on its control.
        $this->signUp('Mario Rossi', 'mario at example.com');
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('input[name="form[values][email]"][value="mario at example.com"]');
        self::assertSame(0, $this->pendingSignups());
        self::assertEmailCount(0);
    }

    public function testSigningUpAgainReplacesTheSignUpWaiting(): void
    {
        $this->openSignup();
        $this->signUp('Mario', 'mario@example.com');
        $first = $this->signupToken();

        $this->signUp('Mario Rossi', 'mario@example.com');
        $second = $this->signupToken();
        self::assertSame(1, $this->pendingSignups());
        $this->client->request('GET', '/portal/customer/register/'.$first);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/portal/customer/register/'.$second);
        self::assertResponseIsSuccessful();
    }

    public function testExpiredSignUpsAreCollected(): void
    {
        $this->openSignup();
        $this->signUp('Mario Rossi', 'mario@example.com');
        $token = $this->signupToken();
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE portal_signup SET expires_at = NOW() - INTERVAL '1 minute'");

        $this->client->request('GET', '/portal/customer/register/'.$token);
        self::assertResponseStatusCodeSame(404);

        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $command = new CommandTester((new Application($kernel))->find('portal:gc'));
        $command->execute([]);
        self::assertStringContainsString('1 expired sign-up(s) deleted.', $command->getDisplay());
        self::assertSame(0, $this->pendingSignups());
    }

    public function testSomeoneSignedInToAnotherPortalMaySignUpHere(): void
    {
        $this->openSignup();
        $container = self::getContainer();
        self::createEmployees($container);
        $container->get(PortalAccess::class)->give('employee', self::createEmployee($container, 'anna@example.com'), self::PORTAL_PASSWORD);
        $this->client->request('GET', '/portal/employee/login');
        $this->client->submitForm('Sign in', ['login' => 'anna@example.com', 'password' => self::PORTAL_PASSWORD]);
        // A password given: changed first.
        $this->client->request('GET', '/portal/employee/password/change');
        $this->client->submitForm('Save my password', [
            'portal_password_change[current]' => self::PORTAL_PASSWORD,
            'portal_password_change[new][first]' => 'another portal passphrase',
            'portal_password_change[new][second]' => 'another portal passphrase',
        ]);

        self::assertResponseRedirects('/portal/employee');

        $this->client->request('GET', '/portal/customer/register');
        self::assertResponseIsSuccessful();
    }

    public function testTheSignUpIsClosedByDefault(): void
    {
        $crawler = $this->client->request('GET', '/portal/customer/login');
        self::assertCount(0, $crawler->filter('a[href="/portal/customer/register"]'));
        $this->client->request('GET', '/portal/customer/register');
        self::assertResponseStatusCodeSame(404);
    }

    public function testAFormAStrangerCantFillIsRefused(): void
    {
        $container = self::getContainer();
        $forms = $container->get(MetadataManagerInterface::class);
        $forms->saveForm('phone_entry', "label: Phone\nobject: customer_phone\nfields: [customer, number]\n");
        $forms->saveForm('customer_name', "label: Name\nobject: customer\nfields: [name]\n");
        $field = $container->get(CreateFieldHandler::class);
        $field(new CreateFieldCommand('customer', 'referrer', 'relation', 'Referred by', settings: ['target' => 'customer', 'onDelete' => 'set_null', 'inverseName' => 'referred']));
        $forms->saveForm('customer_referral', "label: Referral\nobject: customer\nfields: [name, email, referrer]\n");
        $signups = $container->get(PortalSignups::class);

        $field(new CreateFieldCommand('customer', 'secret', 'password', 'Secret'));
        $forms->saveForm('customer_secret', "label: Secret\nobject: customer\nfields: [name, email, secret]\n");
        foreach (['phone_entry' => 'must be one of this object', 'customer_name' => 'must ask for the email field', 'customer_referral' => 'can\'t fill "Referred by"', 'customer_secret' => 'can\'t fill "Secret"', 'nothing' => 'There is no form'] as $form => $why) {
            try {
                $signups->configure('customer', $form, null, []);
                self::fail(\sprintf('The form "%s" was taken.', $form));
            } catch (PortalRefused $refused) {
                self::assertStringContainsString($why, (string) $refused->text);
            }
        }
        $portalObject = $container->get(PortalObjects::class)->find('customer');
        self::assertNotNull($portalObject);
        self::assertSame(['customer_signup' => 'Sign-up'], $signups->fitForms($portalObject));
    }

    public function testOnlyWhoCouldCreateItsRecordsOpensTheSignUp(): void
    {
        self::signIn($this->client, 'anna@example.com', [Permissions::PORTAL, Permissions::record('customer', RecordAction::Read)]);
        $crawler = $this->client->request('GET', '/admin/objects/customer/portal');
        $this->client->submit($crawler->selectButton('Save the sign-up')->form(['portal_signup_settings[form]' => 'customer_signup']));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('creates records you may not create yourself', (string) $this->client->getResponse()->getContent());

        self::signIn($this->client, 'bruno@example.com', [Permissions::PORTAL, Permissions::record('customer', RecordAction::Create), Permissions::record('customer_phone', RecordAction::Create)]);
        $crawler = $this->client->request('GET', '/admin/objects/customer/portal');
        // A role they couldn't grant isn't offered.
        self::assertCount(0, $crawler->filter('select[name="portal_signup_settings[role]"] option[value="ROLE_CUSTOMER"]'));
        $this->client->submit($crawler->selectButton('Save the sign-up')->form(['portal_signup_settings[form]' => 'customer_signup', 'portal_signup_settings[domains]' => "acme.com\nexample.org"]));
        self::assertResponseRedirects('/admin/objects/customer/portal');
        $portalObject = self::getContainer()->get(PortalObjects::class)->find('customer');
        self::assertNotNull($portalObject);
        self::assertSame('customer_signup', $portalObject->signupForm);
        self::assertSame(['acme.com', 'example.org'], $portalObject->signupDomains);
    }

    public function testThePasswordIsChosenByWhoeverHoldsTheMailbox(): void
    {
        $this->openSignup();
        // Signing up asks no password: someone typing another's address chooses none for them.
        $crawler = $this->client->request('GET', '/portal/customer/register');
        self::assertCount(0, $crawler->filter('input[type="password"]'));
        $this->signUp('Mario Rossi', 'mario@example.com');
        $token = $this->signupToken();

        $crawler = $this->client->request('GET', '/portal/customer/register/'.$token);
        self::assertCount(2, $crawler->filter('input[type="password"]'));
        // Too short: nothing made, the link still works.
        $this->choosePassword('short');
        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->customers());
        self::assertSame(1, $this->pendingSignups());

        $this->client->request('GET', '/portal/customer/register/'.$token);
        $this->choosePassword(self::PORTAL_PASSWORD);
        self::assertResponseRedirects('/portal/customer');
        $this->client->request('GET', '/portal/customer/logout');
        $this->client->request('GET', '/portal/customer/login');
        $this->client->submitForm('Sign in', ['login' => 'mario@example.com', 'password' => self::PORTAL_PASSWORD]);
        self::assertResponseRedirects('/portal/customer');
    }

    public function testATakenAddressIsCheckedAsANewOneIs(): void
    {
        $this->openSignup();
        $container = self::getContainer();
        $container->get(PortalAccess::class)->give('customer', self::createCustomer($container, 'Mario', 'mario@example.com'), self::PORTAL_PASSWORD);
        $container->get('mailer.message_logger_listener')->reset();

        // A phone with no number is refused for a taken address as for a new one: the answer
        // tells nothing of the address.
        $container->get(CreateFieldHandler::class)(new CreateFieldCommand('customer_phone', 'kind', 'text', 'Kind'));
        foreach (['mario@example.com', 'luigi@example.com'] as $email) {
            $this->signUpWithRows('Someone', $email, [['values' => ['kind' => 'Mobile', 'number' => '']]]);
            self::assertResponseStatusCodeSame(422);
        }
        self::assertEmailCount(0);
    }

    public function testReopeningTheSignUpChecksItsRoleAgain(): void
    {
        // Opened with a role, then closed: the role stays in the settings.
        $this->openSignup();
        self::getContainer()->get(PortalSignups::class)->configure('customer', null, 'ROLE_CUSTOMER', []);

        self::signIn($this->client, 'bruno@example.com', [Permissions::PORTAL, Permissions::record('customer', RecordAction::Create), Permissions::record('customer_phone', RecordAction::Create)]);
        $crawler = $this->client->request('GET', '/admin/objects/customer/portal');
        $this->client->submit($crawler->selectButton('Save the sign-up')->form(['portal_signup_settings[form]' => 'customer_signup', 'portal_signup_settings[role]' => 'ROLE_CUSTOMER']));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('portal roles you couldn', (string) $this->client->getResponse()->getContent());
        $portalObject = self::getContainer()->get(PortalObjects::class)->find('customer');
        self::assertNotNull($portalObject);
        self::assertNull($portalObject->signupForm);
    }

    /**
     * @param list<string> $domains
     */
    private function openSignup(array $domains = []): void
    {
        self::getContainer()->get(PortalSignups::class)->configure('customer', 'customer_signup', 'ROLE_CUSTOMER', $domains);
    }

    /**
     * @param list<string> $phones
     */
    private function signUp(string $name, string $email, array $phones = []): void
    {
        $this->signUpWithRows($name, $email, array_map(static fn (string $phone): array => ['values' => ['number' => $phone]], $phones));
    }

    /**
     * @param list<array<string, mixed>> $rows the phones section's rows, as posted
     */
    private function signUpWithRows(string $name, string $email, array $rows): void
    {
        $crawler = $this->client->request('GET', '/portal/customer/register');
        self::assertResponseIsSuccessful();
        $form = $crawler->selectButton('Sign up')->form();
        $this->client->request('POST', $form->getUri(), [
            'form' => ['values' => ['name' => $name, 'email' => $email], 'sections' => ['phones' => $rows]],
            'portal_signup' => ['_token' => (string) $crawler->filter('input[name="portal_signup[_token]"]')->attr('value')],
        ]);
    }

    /** On the sign-up's confirmation page. */
    private function choosePassword(string $password): void
    {
        $this->client->submitForm('Create my account', [
            'portal_signup_confirm[password][first]' => $password,
            'portal_signup_confirm[password][second]' => $password,
        ]);
    }

    private function signupToken(): string
    {
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        if (1 !== preg_match('~https?://\S+/portal/customer/register/([A-Za-z0-9_-]{43})~', (string) $mail->getTextBody(), $match)) {
            self::fail('The email carries no sign-up link.');
        }

        return $match[1];
    }

    /**
     * @return list<array{id: string, name: mixed}>
     */
    private function customers(): array
    {
        // Read as the system: the client's requests may have left a portal user signed in.
        self::getContainer()->get('security.token_storage')->setToken(null);

        return array_map(
            static fn (RecordOutput $record): array => ['id' => $record->id, 'name' => $record->get('name')],
            self::getContainer()->get(RecordFinderInterface::class)->latest('customer'),
        );
    }

    private function pendingSignups(): int
    {
        $count = self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM portal_signup');

        return is_numeric($count) ? (int) $count : 0;
    }

    private function clearLimits(): void
    {
        $limits = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $limits);
        $limits->clear();
    }
}
