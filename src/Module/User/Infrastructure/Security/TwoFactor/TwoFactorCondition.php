<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Security\TwoFactor;

use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\AuthenticationContextInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Condition\TwoFactorConditionInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * When a sign-in asks for the second factor (scheb_2fa.yaml): always, but for a session already
 * signed in with both, signed in again by the code as the same account (the account page saving a
 * name or a password): it gave its code already.
 *
 * The bundle decides while the new token is made: the one in the storage is still the session's.
 */
final class TwoFactorCondition implements TwoFactorConditionInterface
{
    public function __construct(
        private readonly TokenStorageInterface $tokens,
    ) {
    }

    public function shouldPerformTwoFactorAuthentication(AuthenticationContextInterface $context): bool
    {
        $current = $this->tokens->getToken();
        if (null === $current || $current instanceof TwoFactorTokenInterface || null === $current->getUser()) {
            return true;
        }

        return $current->getUserIdentifier() !== $context->getUser()->getUserIdentifier();
    }
}
