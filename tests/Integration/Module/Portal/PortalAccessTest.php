<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Portal;

use App\Module\Access\Application\PermissionSynchronizer;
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
use App\Module\Portal\Application\PortalLinks;
use App\Module\Portal\Application\PortalObjects;
use App\Module\Portal\Domain\Exception\PortalRefused;
use App\Module\Portal\Domain\Model\PortalIdentity;
use App\Module\Portal\Domain\Model\PortalIdentityStatus;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Event\RecordWriting;
use App\Module\Record\Contract\Exception\RecordValidationFailed;
use App\Module\Record\Contract\RecordManagerInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Shared\Message\Message;
use App\Tests\Support\CreatesPortalCustomers;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The portal access of a portal object's records: given, invited, its password chosen,
 * deactivated, removed; and an identity following its record (deleted, its email changed) and
 * its object (renamed).
 */
final class PortalAccessTest extends KernelTestCase
{
    use CreatesPortalCustomers;

    private const string PASSWORD = 'a portal passphrase';

    private PortalAccess $access;

    protected function setUp(): void
    {
        self::bootKernel();
        self::createCustomers(self::getContainer());
        $this->access = self::getContainer()->get(PortalAccess::class);
    }

    public function testGivesAccessByAnInvitationWhoseLinkSetsThePasswordOnce(): void
    {
        $id = self::createCustomer(self::getContainer(), 'Mario Rossi', 'Mario.Rossi@Example.com');

        $identity = $this->access->give('customer', $id);

        self::assertSame('mario.rossi@example.com', $identity->email());
        self::assertSame(PortalIdentityStatus::Invited, $identity->status());
        self::assertSame('portal:'.$identity->id->toRfc4122(), $identity->rbacId());
        self::assertEmailCount(1);
        $invitation = self::getMailerMessage();
        self::assertNotNull($invitation);
        self::assertEmailAddressContains($invitation, 'To', 'mario.rossi@example.com');
        $token = self::portalToken($invitation);

        $links = self::getContainer()->get(PortalLinks::class);
        try {
            $links->choosePassword($token, 'too short');
            self::fail('A short password is refused.');
        } catch (PortalRefused $refused) {
            self::assertSame('portal.password.too_short', $refused->text->key);
        }
        $links->choosePassword($token, self::PASSWORD);

        $saved = $this->access->ofRecord('customer', $id);
        self::assertNotNull($saved);
        self::assertSame(PortalIdentityStatus::Active, $saved->status());
        self::assertNotNull($saved->emailVerifiedAt());
        $hash = $saved->passwordHash();
        self::assertNotNull($hash);
        self::assertTrue(self::getContainer()->get(PasswordHasherFactoryInterface::class)->getPasswordHasher(PortalLinks::HASHER)->verify($hash, self::PASSWORD));

        $this->expectExceptionObject(new PortalRefused(new Message('portal.link.not_found', 'This link is no longer valid: ask for a new one.')));
        $links->choosePassword($token, self::PASSWORD);
    }

    public function testRefusesWhatCannotBeGiven(): void
    {
        $container = self::getContainer();
        $noEmail = self::createCustomer($container, 'No Email', null);
        $first = self::createCustomer($container, 'First', 'same@example.com');
        $second = self::createCustomer($container, 'Second', 'SAME@example.com');
        $this->access->give('customer', $first);

        foreach ([
            'portal.access.no_email' => ['customer', $noEmail],
            'portal.access.already_given' => ['customer', $first],
            'portal.access.email_taken' => ['customer', $second],
            'portal.access.record_not_found' => ['customer', '019b0000-0000-7000-8000-000000000000'],
            'portal.access.not_a_portal_object' => ['nothing', $first],
        ] as $key => [$object, $id]) {
            try {
                $this->access->give($object, $id);
                self::fail(\sprintf('%s is refused.', $key));
            } catch (PortalRefused $refused) {
                self::assertSame($key, $refused->text->key);
            }
        }
    }

    public function testDeactivatesActivatesAndRemoves(): void
    {
        $container = self::getContainer();
        $identity = $this->invitedAndActive($container, 'anna@example.com');

        $this->access->deactivate($identity);
        self::assertSame(PortalIdentityStatus::Deactivated, $this->reload($identity)->status());
        try {
            $this->access->sendReset($this->reload($identity));
            self::fail('A deactivated identity gets no reset.');
        } catch (PortalRefused $refused) {
            self::assertSame('portal.access.not_active', $refused->text->key);
        }

        $this->access->activate($this->reload($identity));
        self::assertSame(PortalIdentityStatus::Active, $this->reload($identity)->status());

        $this->access->remove($this->reload($identity));
        self::assertNull($this->access->ofRecord('customer', $identity->recordId));
    }

    public function testAnObjectWithIdentitiesCannotStopBeingAPortalObject(): void
    {
        $objects = self::getContainer()->get(PortalObjects::class);
        $this->access->give('customer', self::createCustomer(self::getContainer(), 'Anna', 'anna@example.com'));

        try {
            $objects->disable('customer');
            self::fail('The portal object still has identities.');
        } catch (PortalRefused $refused) {
            self::assertSame('portal.object.has_identities', $refused->text->key);
        }
        foreach ($this->access->all('customer') as $identity) {
            $this->access->remove($identity);
        }
        $objects->disable('customer');
        self::assertNull($objects->find('customer'));
    }

    public function testTheEmailFieldMustBeAnEmailFieldOfTheObject(): void
    {
        $this->expectException(PortalRefused::class);
        self::getContainer()->get(PortalObjects::class)->enable('customer', 'name');
    }

    public function testTheLoginFieldsAreUniqueFieldsAndFollowTheModel(): void
    {
        $container = self::getContainer();
        $objects = $container->get(PortalObjects::class);
        $container->get(CreateFieldHandler::class)(new CreateFieldCommand('customer', 'username', 'text', 'Username', isUnique: true));

        foreach ([['name'], ['nothing']] as $loginFields) {
            try {
                $objects->enable('customer', 'email', $loginFields);
                self::fail(\sprintf('"%s" is no login field.', $loginFields[0]));
            } catch (PortalRefused) {
                self::assertSame(['email'], $objects->find('customer')?->signInFields());
            }
        }
        $objects->enable('customer', 'email', ['username', 'email']);

        $metadata = $container->get(MetadataManagerInterface::class);
        $metadata->renameField('customer', 'username', 'login');
        // Read again: the rename changed it behind the service's back.
        self::assertSame(['login', 'email'], $container->get(PortalObjects::class)->find('customer')?->signInFields());
    }

    public function testAnObjectWhosePortalAddressIsTakenIsNoPortalObject(): void
    {
        $container = self::getContainer();
        $container->get(CreateObjectHandler::class)(new CreateObjectCommand('login', 'Login', 'Logins'));
        $container->get(CreateFieldHandler::class)(new CreateFieldCommand('login', 'email', 'email', 'Email'));

        $this->expectException(PortalRefused::class);
        $container->get(PortalObjects::class)->enable('login', 'email');
    }

    public function testTheSameEmailHasAnIdentityInEachPortal(): void
    {
        $container = self::getContainer();
        self::createEmployees($container);
        $customer = $this->access->give('customer', self::createCustomer($container, 'Anna', 'anna@example.com'));
        $employee = $this->access->give('employee', self::createEmployee($container, 'Anna@example.com'));

        self::assertFalse($customer->id->equals($employee->id));
        self::assertSame($employee->id->toRfc4122(), $this->access->byEmail('employee', 'anna@example.com')?->id->toRfc4122());
        $this->expectException(PortalRefused::class);
        $this->access->give('customer', self::createCustomer($container, 'Anna again', 'anna@example.com'));
    }

    public function testTheRecordDeletedTakesItsAccess(): void
    {
        $identity = $this->access->give('customer', self::createCustomer(self::getContainer(), 'Anna', 'anna@example.com'));

        self::getContainer()->get(RecordManagerInterface::class)->delete('customer', $identity->recordId);

        self::assertNull($this->access->find($identity->id->toRfc4122()));
    }

    public function testTheIdentityFollowsTheRecordsEmailUnverifiedUntilConfirmed(): void
    {
        $container = self::getContainer();
        $identity = $this->invitedAndActive($container, 'anna@example.com');
        $records = $container->get(RecordManagerInterface::class);

        $records->update($identity->recordId, new RecordInput('customer', ['email' => 'Anna.New@Example.com']));

        $changed = $this->reload($identity);
        self::assertSame('anna.new@example.com', $changed->email());
        self::assertNull($changed->emailVerifiedAt());
        self::assertSame(PortalIdentityStatus::Active, $changed->status());
        self::assertEmailCount(1);
        $verification = self::getMailerMessage();
        self::assertNotNull($verification);
        self::assertEmailAddressContains($verification, 'To', 'anna.new@example.com');
        $container->get(PortalLinks::class)->verify(self::portalToken($verification));
        self::assertNotNull($this->reload($identity)->emailVerifiedAt());
    }

    public function testARecordWithAccessKeepsAnEmailNoOtherIdentityHas(): void
    {
        $container = self::getContainer();
        $anna = $this->access->give('customer', self::createCustomer($container, 'Anna', 'anna@example.com'));
        $this->access->give('customer', self::createCustomer($container, 'Bea', 'bea@example.com'));
        $records = $container->get(RecordManagerInterface::class);

        foreach (['', 'BEA@example.com'] as $email) {
            try {
                $records->update($anna->recordId, new RecordInput('customer', ['email' => $email]));
                self::fail(\sprintf('"%s" is refused.', $email));
            } catch (RecordValidationFailed) {
                self::assertSame('anna@example.com', $this->reload($anna)->email());
            }
        }
    }

    /**
     * The new address takes the sign-in (a reset mailed there signs in as the record): a member
     * who may edit the record but not its portal access may not move it. A change of case only
     * moves nothing, and needs no permission.
     */
    public function testMovingTheEmailOfARecordWithAccessNeedsThePortalPermission(): void
    {
        $container = self::getContainer();
        $identity = $this->invitedAndActive($container, 'anna@example.com');
        $records = $container->get(RecordManagerInterface::class);
        $editor = [Permissions::record('customer', RecordAction::Read), Permissions::record('customer', RecordAction::Update)];

        $this->signInWith('editor@example.com', $editor);
        try {
            $records->update($identity->recordId, new RecordInput('customer', ['email' => 'mallory@example.com']));
            self::fail('Moving the email needs admin.portal.');
        } catch (RecordValidationFailed) {
            self::assertSame('anna@example.com', $this->reload($identity)->email());
        }
        $records->update($identity->recordId, new RecordInput('customer', ['email' => 'Anna@Example.com']));
        self::assertEmailCount(0);

        $this->signInWith('portal.admin@example.com', [...$editor, Permissions::PORTAL]);
        $records->update($identity->recordId, new RecordInput('customer', ['email' => 'anna@example.org']));
        self::assertSame('anna@example.org', $this->reload($identity)->email());
    }

    /**
     * admin.portal is no way to records: an access giving portal roles the member couldn't grant
     * is neither given, nor given a password, nor moved to another address by them.
     */
    public function testAnAccessWhoseRolesExceedTheMemberIsNotHandedOverByThem(): void
    {
        $container = self::getContainer();
        $container->get(PermissionSynchronizer::class)->syncAll();
        $read = Permissions::record('customer', RecordAction::Read);
        $update = Permissions::record('customer', RecordAction::Update);
        $container->get(WorkspaceRolesInterface::class)->createRole('ROLE_CUSTOMER', null, [$read, Permissions::record('customer', RecordAction::Delete)], RoleAudience::Portal);
        $container->get(PortalObjects::class)->setDefaultRole('customer', 'ROLE_CUSTOMER');
        $anna = self::createCustomer($container, 'Anna Neri', 'anna@example.com');
        $identity = $this->access->give('customer', $anna, self::PASSWORD);
        $mario = self::createCustomer($container, 'Mario Rossi', 'mario@example.com');

        // Not customer delete, which the role gives.
        $this->signInWith('portal.admin@example.com', [$read, $update, Permissions::PORTAL]);
        foreach ([
            fn () => $this->access->give('customer', $mario, self::PASSWORD),
            fn () => $this->access->give('customer', $mario),
            fn () => $this->access->setPassword($identity, 'a password of my own'),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('Refused.');
            } catch (PortalRefused $refused) {
                self::assertSame('portal.access.role_not_grantable', $refused->text->key);
            }
        }
        self::assertNull($this->access->ofRecord('customer', $mario));
        try {
            $container->get(RecordManagerInterface::class)->update($anna, new RecordInput('customer', ['email' => 'mallory@example.com']));
            self::fail('Moving the email is refused.');
        } catch (RecordValidationFailed) {
            self::assertSame('anna@example.com', $this->reload($identity)->email());
        }
    }

    /**
     * A permission assigned to the identity directly (rbac:assign) counts as its roles do.
     */
    public function testAPermissionAssignedDirectlyCountsToo(): void
    {
        $container = self::getContainer();
        $container->get(PermissionSynchronizer::class)->syncAll();
        $identity = $this->access->give('customer', self::createCustomer($container, 'Anna Neri', 'anna@example.com'), self::PASSWORD);
        $container->get(RbacManagerInterface::class)->assign($identity->rbacId(), Permissions::record('customer', RecordAction::Delete));

        $this->signInWith('portal.admin@example.com', [Permissions::record('customer', RecordAction::Read), Permissions::PORTAL]);
        try {
            $this->access->setPassword($identity, 'a password of my own');
            self::fail('Refused.');
        } catch (PortalRefused $refused) {
            self::assertSame('portal.access.role_not_grantable', $refused->text->key);
        }
    }

    /**
     * A listener of RecordWriting may set the email (a workflow run before the write): the check
     * is on the value stored, not on the one given.
     */
    public function testTheEmailMoveIsCheckedOnTheValuesTheListenersLeave(): void
    {
        $container = self::getContainer();
        $identity = $this->invitedAndActive($container, 'anna@example.com');
        $container->get(EventDispatcherInterface::class)->addListener(RecordWriting::class, static function (RecordWriting $event): void {
            $event->setValue('email', 'mallory@example.com');
        });
        $this->signInWith('editor@example.com', [Permissions::record('customer', RecordAction::Read), Permissions::record('customer', RecordAction::Update)]);

        try {
            $container->get(RecordManagerInterface::class)->update($identity->recordId, new RecordInput('customer', ['name' => 'Anna B.']));
            self::fail('Moving the email needs admin.portal, whoever sets it.');
        } catch (RecordValidationFailed) {
            self::assertSame('anna@example.com', $this->reload($identity)->email());
        }
    }

    /**
     * A login field is what the person signs in with, as the email is: an editor without
     * admin.portal may not change it; the same value written again is no change.
     */
    public function testChangingALoginFieldOfARecordWithAccessNeedsThePortalPermission(): void
    {
        $container = self::getContainer();
        $container->get(CreateFieldHandler::class)(new CreateFieldCommand('customer', 'username', 'text', 'Username', isUnique: true));
        $container->get(PortalObjects::class)->enable('customer', 'email', ['username', 'email']);
        $records = $container->get(RecordManagerInterface::class);
        $identity = $this->access->give('customer', $records->create(new RecordInput('customer', ['name' => 'Anna', 'email' => 'anna@example.com', 'username' => 'anna']))->id);
        $editor = [Permissions::record('customer', RecordAction::Read), Permissions::record('customer', RecordAction::Update)];

        $this->signInWith('editor@example.com', $editor);
        try {
            $records->update($identity->recordId, new RecordInput('customer', ['username' => 'mallory']));
            self::fail('Changing a login field needs admin.portal.');
        } catch (RecordValidationFailed) {
            self::assertSame('anna', $records->find('customer', $identity->recordId)?->get('username'));
        }
        $records->update($identity->recordId, new RecordInput('customer', ['username' => 'anna', 'name' => 'Anna B.']));

        $this->signInWith('portal.admin@example.com', [...$editor, Permissions::PORTAL]);
        $records->update($identity->recordId, new RecordInput('customer', ['username' => 'anna.b']));
        self::assertSame('anna.b', $records->find('customer', $identity->recordId)?->get('username'));
    }

    public function testTheCurrentPasswordIsGuessedFiveTimesAQuarterOfAnHour(): void
    {
        $identity = $this->invitedAndActive(self::getContainer(), 'anna@example.com');
        self::getContainer()->get('cache.rate_limiter')->clear();

        for ($try = 1; $try <= 5; ++$try) {
            try {
                $this->access->changePassword($identity, 'a wrong guess', 'a new portal passphrase');
                self::fail('The guess is wrong.');
            } catch (PortalRefused $refused) {
                self::assertSame('portal.password.wrong_current', $refused->text->key);
            }
        }
        try {
            $this->access->changePassword($identity, self::PASSWORD, 'a new portal passphrase');
            self::fail('The sixth try is refused, the right password too.');
        } catch (PortalRefused $refused) {
            self::assertSame('portal.password.too_many_tries', $refused->text->key);
        } finally {
            self::getContainer()->get('cache.rate_limiter')->clear();
        }
    }

    public function testAnInvitedIdentityIsInvitedAgainAtItsNewAddress(): void
    {
        $identity = $this->access->give('customer', self::createCustomer(self::getContainer(), 'Anna', 'anna@example.com'));

        self::getContainer()->get(RecordManagerInterface::class)->update($identity->recordId, new RecordInput('customer', ['email' => 'anna@example.org']));

        self::assertEmailCount(2);
        $invitation = self::getMailerMessage(1);
        self::assertNotNull($invitation);
        self::assertEmailAddressContains($invitation, 'To', 'anna@example.org');
        self::choosePortalPassword(self::getContainer(), $invitation, self::PASSWORD);
        self::assertSame(PortalIdentityStatus::Active, $this->reload($identity)->status());
    }

    public function testFollowsTheObjectRenamed(): void
    {
        $identity = $this->access->give('customer', self::createCustomer(self::getContainer(), 'Anna', 'anna@example.com'));

        self::getContainer()->get(MetadataManagerInterface::class)->renameObject('customer', 'client');

        self::assertNotNull(self::getContainer()->get(PortalObjects::class)->find('client'));
        self::assertSame('client', $this->reload($identity)->object);
    }

    private function invitedAndActive(ContainerInterface $container, string $email): PortalIdentity
    {
        // Its invitation is the only mail counted: the one choosePortalPassword() reads.
        $container->get('mailer.message_logger_listener')->reset();
        $identity = $this->access->give('customer', self::createCustomer($container, 'Someone', $email));
        self::choosePortalPassword($container, self::getMailerMessage(), self::PASSWORD);
        // The tests count the mails each sends from here.
        self::getContainer()->get('mailer.message_logger_listener')->reset();

        return $this->reload($identity);
    }

    /**
     * @param list<string> $items
     */
    private function signInWith(string $email, array $items): void
    {
        $container = self::getContainer();
        $container->get(UserManagerInterface::class)->createUser($email, self::PASSWORD, 'Ada', 'Lovelace');
        $container->get(PermissionSynchronizer::class)->syncAll();
        foreach ($items as $item) {
            $container->get(RbacManagerInterface::class)->assign($email, $item);
        }
        $user = $container->get(UserProvider::class)->loadUserByIdentifier($email);
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
    }

    private function reload(PortalIdentity $identity): PortalIdentity
    {
        return $this->access->find($identity->id->toRfc4122()) ?? throw new \LogicException('The identity is gone.');
    }
}
