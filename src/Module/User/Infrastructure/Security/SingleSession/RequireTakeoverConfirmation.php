<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Security\SingleSession;

use App\Module\User\Application\SingleSession\PendingTakeover;
use App\Module\User\Application\SingleSession\SessionTakeoverRequired;
use App\Module\User\Application\SingleSession\SingleSessionPolicy;
use App\Module\User\Infrastructure\Security\SecurityUser;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * One session per account: a sign-in with a password while the account has a session in use
 * elsewhere waits for a confirmation. The password was checked first (CheckCredentialsListener, at
 * priority 0): a wrong one fails as usual, and never tells whether the account is signed in.
 *
 * Only a typed password asks: the confirmation itself (SessionTakeoverAuthenticator), a
 * "keep me signed in" cookie and the sign-ins of the code (an invitation accepted, a password
 * changed) go on, and sign the other sessions out.
 */
#[AsEventListener(priority: -16)]
final class RequireTakeoverConfirmation
{
    public function __construct(
        private readonly SingleSessionPolicy $policy,
        private readonly RequestStack $requests,
    ) {
    }

    public function __invoke(CheckPassportEvent $event): void
    {
        $passport = $event->getPassport();
        $request = $this->requests->getCurrentRequest();
        if (!$this->policy->isEnabled() || null === $request || !$request->hasSession()
            || !$passport->hasBadge(PasswordCredentials::class) || !$passport->getBadge(PasswordCredentials::class)?->isResolved()) {
            return;
        }
        $user = $passport->getUser();
        if (!$user instanceof SecurityUser || !$this->policy->isInUse($user->getSessionStamp(), $user->getSessionActiveUntil())) {
            return;
        }

        // A session id fixed by someone else must not carry the confirmation: it gets a new one,
        // which only this browser receives.
        $request->getSession()->migrate(true);
        (new PendingTakeover(
            $user->getUserIdentifier(),
            $request->getPayload()->getBoolean('_remember_me'),
            $this->policy->now()->getTimestamp() + PendingTakeover::LIFETIME_SECONDS,
        ))->store($request->getSession());

        throw new SessionTakeoverRequired();
    }
}
