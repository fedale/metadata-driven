<?php

declare(strict_types=1);

namespace App\Module\User\Application\SingleSession;

use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * The password was right, but the account has a session in use elsewhere: the sign-in waits for
 * a confirmation (PendingTakeover), which the login page asks for.
 */
final class SessionTakeoverRequired extends AuthenticationException
{
    public function getMessageKey(): string
    {
        return 'Signing in here signs you out of your other sessions.';
    }
}
