<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Security\TwoFactor;

use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvent;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvents;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

/**
 * Five codes (or backup codes) every five minutes per account, whatever the browser
 * (rate_limiter.yaml, two_factor_code): six digits are a million, which a password's own throttling
 * does not cover once the password is known. The try is taken before the code is checked; a right
 * code gives the tries back, as the password's throttling does.
 */
#[AsEventListener(event: TwoFactorAuthenticationEvents::ATTEMPT, method: 'attempt')]
#[AsEventListener(event: TwoFactorAuthenticationEvents::SUCCESS, method: 'succeeded')]
final class ThrottleTwoFactorCodes
{
    public const string TOO_MANY = 'two_factor.too_many';

    public function __construct(
        private readonly RateLimiterFactoryInterface $twoFactorCodeLimiter,
    ) {
    }

    public function attempt(TwoFactorAuthenticationEvent $event): void
    {
        if (!$this->twoFactorCodeLimiter->create($event->getToken()->getUserIdentifier())->consume()->isAccepted()) {
            throw new CustomUserMessageAuthenticationException(self::TOO_MANY);
        }
    }

    public function succeeded(TwoFactorAuthenticationEvent $event): void
    {
        $this->twoFactorCodeLimiter->create($event->getToken()->getUserIdentifier())->reset();
    }
}
