<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Security\Passkey;

use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * Signed in with a passkey. A class of its own because the second factor is asked by the token's
 * class (scheb_2fa.yaml, security_tokens), and a passkey needs none.
 */
final class PasskeyToken extends PostAuthenticationToken
{
}
