<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Portal;

use App\Module\Portal\Domain\Model\PortalIdentity;
use App\Module\Portal\Domain\Model\PortalIdentityStatus;
use App\Module\Portal\Domain\Model\PortalLinkKind;
use App\Module\Portal\Domain\Model\PortalObject;
use PHPUnit\Framework\TestCase;

final class PortalIdentityTest extends TestCase
{
    public function testAnInvitationWaitsForItsPasswordWhichVerifiesTheAddress(): void
    {
        $identity = PortalIdentity::invite(' Mario@Example.COM ', 'customer', '42', new \DateTimeImmutable());

        self::assertSame('mario@example.com', $identity->email());
        self::assertSame(PortalIdentityStatus::Invited, $identity->status());
        self::assertFalse($identity->maySignIn());
        self::assertNull($identity->emailVerifiedAt());

        $identity->choosePassword('hash', new \DateTimeImmutable());

        self::assertSame(PortalIdentityStatus::Active, $identity->status());
        self::assertTrue($identity->maySignIn());
        self::assertNotNull($identity->emailVerifiedAt());
    }

    public function testDeactivatedComesFirstEvenWhileInvited(): void
    {
        $identity = PortalIdentity::invite('mario@example.com', 'customer', '42', new \DateTimeImmutable());

        $identity->deactivate();

        self::assertSame(PortalIdentityStatus::Deactivated, $identity->status());
        $identity->choosePassword('hash', new \DateTimeImmutable());
        self::assertFalse($identity->maySignIn());
        $identity->activate();
        self::assertTrue($identity->maySignIn());
    }

    public function testANewAddressIsUnverifiedTheSameOneChangesNothing(): void
    {
        $identity = PortalIdentity::invite('mario@example.com', 'customer', '42', new \DateTimeImmutable());
        $identity->choosePassword('hash', new \DateTimeImmutable());

        $identity->changeEmail('MARIO@example.com');
        self::assertNotNull($identity->emailVerifiedAt());

        $identity->changeEmail('mario@example.org');
        self::assertSame('mario@example.org', $identity->email());
        self::assertNull($identity->emailVerifiedAt());
    }

    public function testItsRbacIdIsNeverItsEmail(): void
    {
        $identity = PortalIdentity::invite('mario@example.com', 'customer', '42', new \DateTimeImmutable());

        self::assertSame('portal:'.$identity->id->toRfc4122(), $identity->rbacId());
    }

    public function testOnlyAVerificationAsksForNoPassword(): void
    {
        self::assertTrue(PortalLinkKind::Invitation->setsPassword());
        self::assertTrue(PortalLinkKind::Reset->setsPassword());
        self::assertFalse(PortalLinkKind::Verification->setsPassword());
        self::assertSame('+1 hour', PortalLinkKind::Reset->lifetime());
    }

    public function testAPasswordAnAdminGaveIsToChangeUntilThePersonChoosesTheirs(): void
    {
        $identity = PortalIdentity::withPassword('mario@example.com', 'customer', '42', 'given', new \DateTimeImmutable());

        self::assertTrue($identity->maySignIn());
        self::assertTrue($identity->isPasswordChangeRequired());
        self::assertNull($identity->emailVerifiedAt());
        $identity->changePassword('own');
        self::assertFalse($identity->isPasswordChangeRequired());

        $identity->givePassword('given again');
        self::assertTrue($identity->isPasswordChangeRequired());
        // A link (a reset) clears it too: the person chose the password.
        $identity->choosePassword('own again', new \DateTimeImmutable());
        self::assertFalse($identity->isPasswordChangeRequired());
    }

    public function testAPortalObjectSignsInWithItsEmailFieldUntilLoginFieldsAreChosen(): void
    {
        $now = new \DateTimeImmutable();

        self::assertSame(['email'], (new PortalObject('customer', 'email', $now))->signInFields());
        self::assertSame(['username', 'email'], (new PortalObject('customer', 'email', $now, ['username', 'email']))->signInFields());
        self::assertSame([], (new PortalObject('customer', null, $now))->signInFields());
    }
}
