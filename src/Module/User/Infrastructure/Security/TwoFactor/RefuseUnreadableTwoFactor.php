<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Security\TwoFactor;

use App\Module\User\Infrastructure\Security\Passkey\PasskeyBadge;
use App\Module\User\Infrastructure\Security\SecurityUser;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * An account with 2FA on whose key this installation cannot decrypt (SECURITY_TOTP_KEY missing, or
 * another than the one it was turned on with): its code cannot be checked, so the sign-in fails,
 * with a message, instead of the bundle's error page, and never goes on without the code.
 *
 * Priority -32: after the password is checked (0), so that a wrong one fails as usual and tells
 * nothing of the account's 2FA.
 */
#[AsEventListener(priority: -32)]
final class RefuseUnreadableTwoFactor
{
    public const string MESSAGE = 'Two-factor authentication cannot be checked on this installation (SECURITY_TOTP_KEY): ask an administrator.';

    public function __invoke(CheckPassportEvent $event): void
    {
        // A passkey's sign-in asks for no code (PasskeyToken).
        if ($event->getPassport()->hasBadge(PasskeyBadge::class)) {
            return;
        }
        $user = $event->getPassport()->getUser();
        if ($user instanceof SecurityUser && $user->hasUnreadableTotpKey()) {
            throw new CustomUserMessageAuthenticationException(self::MESSAGE);
        }
    }
}
