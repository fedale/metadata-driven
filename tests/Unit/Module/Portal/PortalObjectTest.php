<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Portal;

use App\Module\Portal\Domain\Model\PortalObject;
use PHPUnit\Framework\TestCase;

final class PortalObjectTest extends TestCase
{
    public function testTheSignUpIsOpenWithAFormOnly(): void
    {
        $portalObject = new PortalObject('customer', 'email', new \DateTimeImmutable());

        self::assertFalse($portalObject->isSignupOpen());
        self::assertTrue($portalObject->withSignup('customer_signup', null, [])->isSignupOpen());
    }

    public function testAnyAddressSignsUpWhenNoDomainIsListed(): void
    {
        self::assertTrue((new PortalObject('customer', 'email', new \DateTimeImmutable()))->allowsSignupOf('mario@example.com'));
    }

    public function testOnlyTheListedDomainsSignUpExactly(): void
    {
        $portalObject = (new PortalObject('employee', 'email', new \DateTimeImmutable()))->withSignup('employee_signup', null, ['acme.com']);

        self::assertTrue($portalObject->allowsSignupOf('mario@ACME.com'));
        self::assertFalse($portalObject->allowsSignupOf('mario@mail.acme.com'));
        self::assertFalse($portalObject->allowsSignupOf('mario@acme.com.example.org'));
        self::assertFalse($portalObject->allowsSignupOf('mario.acme.com'));
    }

    public function testTheSignUpSettingsKeepTheRest(): void
    {
        $portalObject = new PortalObject('customer', 'email', new \DateTimeImmutable('2026-12-01'), ['username'], 'ROLE_CUSTOMER');
        $open = $portalObject->withSignup('customer_signup', 'ROLE_GUEST', ['acme.com']);

        self::assertSame(['username'], $open->loginFields);
        self::assertSame('ROLE_CUSTOMER', $open->defaultRole);
        self::assertSame('ROLE_GUEST', $open->signupRole);
        self::assertEquals($portalObject->createdAt, $open->createdAt);
    }
}
