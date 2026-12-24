<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Security\Passkey;

use Symfony\Component\Security\Http\Authenticator\Passport\Badge\BadgeInterface;

/**
 * On the passport of a sign-in with a passkey, whose signature its authenticator has checked:
 * what tells it from the sign-ins that asked for nothing.
 */
final readonly class PasskeyBadge implements BadgeInterface
{
    /**
     * @param bool $confirmed one session per account: signing the others out was confirmed
     */
    public function __construct(
        public bool $confirmed = false,
    ) {
    }

    public function isResolved(): bool
    {
        return true;
    }
}
