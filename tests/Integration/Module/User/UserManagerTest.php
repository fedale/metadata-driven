<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\User;

use App\Module\User\Contract\Exception\UserException;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Domain\Repository\UserRepository;
use App\Module\User\Infrastructure\Security\SecurityUser;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Shared\Workspace\Workspaces;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;

final class UserManagerTest extends KernelTestCase
{
    private const string PASSWORD = 'correct horse battery staple';

    public function testCreatesAUserWithItsProfile(): void
    {
        self::getContainer()->get(UserManagerInterface::class)->createUser('  Ada@Example.COM ', self::PASSWORD, 'Ada', 'Lovelace');

        $user = self::getContainer()->get(UserRepository::class)->findByEmail('ada@example.com');
        self::assertNotNull($user);
        self::assertSame('ada@example.com', $user->getEmail());
        self::assertSame('Ada Lovelace', $user->getDisplayName());
        self::assertSame('Ada', $user->getProfile()?->getFirstName());
        self::assertNotSame(self::PASSWORD, $user->getPasswordHash());

        $securityUser = self::getContainer()->get(UserProvider::class)->loadUserByIdentifier('ADA@example.com');
        self::assertSame(['ROLE_USER'], $securityUser->getRoles());
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($securityUser, self::PASSWORD));
    }

    public function testRefusesInvalidInput(): void
    {
        $users = self::getContainer()->get(UserManagerInterface::class);
        $users->createUser('ada@example.com', self::PASSWORD);

        foreach ([
            ['not-an-email', self::PASSWORD, 'not a valid email'],
            ['ADA@example.com', self::PASSWORD, 'already exists'],
            ['bob@example.com', 'short', 'at least 12 characters'],
        ] as [$email, $password, $message]) {
            try {
                $users->createUser($email, $password);
                self::fail($email.' accepted');
            } catch (UserException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testUnknownUsersAreNotFound(): void
    {
        $this->expectException(UserNotFoundException::class);

        self::getContainer()->get(UserProvider::class)->loadUserByIdentifier('ghost@example.com');
    }

    public function testCreatesAUserFromTheConsole(): void
    {
        $command = new CommandTester((new Application(self::bootKernel()))->find('user:create'));
        $command->execute(['email' => 'grace@example.com', '--first-name' => 'Grace', '--last-name' => 'Hopper', '--password' => self::PASSWORD]);

        $command->assertCommandIsSuccessful();
        self::assertStringContainsString('rbac:assign grace@example.com <role>', $command->getDisplay());
        $user = self::getContainer()->get(UserProvider::class)->loadUserByIdentifier('grace@example.com');
        self::assertInstanceOf(SecurityUser::class, $user);
        self::assertSame('Grace Hopper', $user->getDisplayName());
    }

    public function testKeepsTheLanguageOfTheUser(): void
    {
        $users = self::getContainer()->get(UserManagerInterface::class);
        $users->createUser('grace@example.com', self::PASSWORD);
        $provider = self::getContainer()->get(UserProvider::class);
        self::assertNull($provider->loadUserByIdentifier('grace@example.com')->getLocale());

        $users->changeLocale('grace@example.com', 'it');
        self::assertSame('it', $provider->loadUserByIdentifier('grace@example.com')->getLocale());
        $users->changeLocale('grace@example.com', null);
        self::assertNull($provider->loadUserByIdentifier('grace@example.com')->getLocale());

        $this->expectExceptionMessage('"fr" is no language of the application (en, it).');
        $users->changeLocale('grace@example.com', 'fr');
    }

    public function testADeactivatedAccountSignsInNowhereUntilActivatedAgain(): void
    {
        $users = self::getContainer()->get(UserManagerInterface::class);
        $users->createUser('grace@example.com', self::PASSWORD);
        $provider = self::getContainer()->get(UserProvider::class);

        self::assertTrue($users->deactivate('grace@example.com'));
        self::assertFalse($users->deactivate('grace@example.com'), 'Deactivated already.');
        try {
            $provider->loadUserByIdentifier('grace@example.com');
            self::fail('A deactivated account was loaded.');
        } catch (UserNotFoundException) {
        }
        self::assertNull($users->requestPasswordReset('grace@example.com'), 'No password reset either.');

        self::assertTrue($users->activate('grace@example.com'));
        self::assertFalse($users->activate('grace@example.com'), 'Active already.');
        self::assertSame('grace@example.com', $provider->loadUserByIdentifier('grace@example.com')->getUserIdentifier());
    }

    public function testAnAddressIsVerifiedOnceALinkMailedToItIsFollowed(): void
    {
        $users = self::getContainer()->get(UserManagerInterface::class);
        $users->createUser('grace@example.com', self::PASSWORD);
        self::assertFalse($users->profile('grace@example.com')->emailVerified, 'A password typed proves no address.');

        $reset = $users->requestPasswordReset('grace@example.com');
        self::assertNotNull($reset);
        $users->resetPassword($reset->token, 'another horse battery staple');
        $verifiedAt = self::getContainer()->get(UserRepository::class)->findByEmail('grace@example.com')?->getEmailVerifiedAt();
        self::assertNotNull($verifiedAt);
        self::assertTrue($users->profile('grace@example.com')->emailVerified);

        // The first time is kept.
        $again = $users->requestPasswordReset('grace@example.com');
        self::assertNotNull($again);
        $users->resetPassword($again->token, self::PASSWORD);
        self::assertEquals($verifiedAt, self::getContainer()->get(UserRepository::class)->findByEmail('grace@example.com')?->getEmailVerifiedAt());
    }

    public function testTheWelcomeLinkVerifiesTheAddress(): void
    {
        $users = self::getContainer()->get(UserManagerInterface::class);
        $users->createUser('grace@example.com', self::PASSWORD);
        // As an account an admin made: its password to be chosen.
        $repository = self::getContainer()->get(UserRepository::class);
        $user = $repository->findByEmail('grace@example.com');
        self::assertNotNull($user);
        $user->requirePasswordChange();
        $repository->save($user);
        $welcome = $users->requestWelcomeLink('grace@example.com');
        self::assertNotNull($welcome);

        $users->resetPassword($welcome->token, 'another horse battery staple');

        self::assertTrue($users->profile('grace@example.com')->emailVerified);
    }

    public function testAnAcceptedInvitationVerifiesTheAddress(): void
    {
        $users = self::getContainer()->get(UserManagerInterface::class);
        $workspace = self::getContainer()->get(Workspaces::class)->bySlug('default');
        self::assertNotNull($workspace);

        // A new account, made by the invitation.
        $token = $users->invite('linus@example.com', $workspace->id, 'olga@example.com', true);
        $users->acceptInvitation($workspace->id, $token, self::PASSWORD);
        self::assertTrue($users->profile('linus@example.com')->emailVerified);

        // An existing one, made with a password typed.
        $users->createUser('grace@example.com', self::PASSWORD);
        $users->removeFromWorkspace('grace@example.com', $workspace->id);
        self::assertFalse($users->profile('grace@example.com')->emailVerified);
        $token = $users->invite('grace@example.com', $workspace->id, 'olga@example.com', true);
        $users->acceptInvitation($workspace->id, $token, self::PASSWORD);
        self::assertTrue($users->profile('grace@example.com')->emailVerified);
    }

    public function testADeactivatedAccountAcceptsNoInvitation(): void
    {
        $users = self::getContainer()->get(UserManagerInterface::class);
        $users->createUser('grace@example.com', self::PASSWORD);
        $workspace = self::getContainer()->get(Workspaces::class)->bySlug('default');
        self::assertNotNull($workspace);
        $users->removeFromWorkspace('grace@example.com', $workspace->id);
        $token = $users->invite('grace@example.com', $workspace->id, 'olga@example.com', true);
        $users->deactivate('grace@example.com');

        try {
            $users->acceptInvitation($workspace->id, $token, self::PASSWORD);
            self::fail('A deactivated account accepted an invitation.');
        } catch (UserException $e) {
            self::assertStringContainsString('not the password', $e->getMessage(), 'As a wrong password: nothing told.');
        }
        self::assertNotContains('grace@example.com', $users->membersOf($workspace->id));
    }

    public function testTheOnlySystemAdminWhoCanSignInIsNotDeactivated(): void
    {
        $users = self::getContainer()->get(UserManagerInterface::class);
        $users->createUser('olga@example.com', self::PASSWORD);
        $users->createUser('piet@example.com', self::PASSWORD);
        $users->setSystemAdmin('olga@example.com', true);
        $users->setSystemAdmin('piet@example.com', true);

        self::assertTrue($users->deactivate('piet@example.com'), 'Another one is left.');
        $this->expectExceptionMessage('It is the only system admin who can sign in');
        $users->deactivate('olga@example.com');
    }

    public function testDeactivatesAndActivatesAnAccountFromTheConsole(): void
    {
        $users = self::getContainer()->get(UserManagerInterface::class);
        $users->createUser('grace@example.com', self::PASSWORD);
        $application = new Application(self::bootKernel());

        $command = new CommandTester($application->find('user:deactivate'));
        $command->execute(['email' => 'grace@example.com']);
        $command->assertCommandIsSuccessful();
        self::assertFalse($this->isActive('grace@example.com'));

        $command = new CommandTester($application->find('user:activate'));
        $command->execute(['email' => 'grace@example.com']);
        $command->assertCommandIsSuccessful();
        self::assertTrue($this->isActive('grace@example.com'));

        self::assertSame(1, $command->execute(['email' => 'ghost@example.com']));
        self::assertStringContainsString('No user has the email', $command->getDisplay());
    }

    private function isActive(string $email): bool
    {
        return true === self::getContainer()->get(Connection::class)->fetchOne('SELECT is_active FROM core.app_user WHERE email = ?', [$email]);
    }
}
