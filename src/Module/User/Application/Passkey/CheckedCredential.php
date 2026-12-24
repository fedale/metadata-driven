<?php

declare(strict_types=1);

namespace App\Module\User\Application\Passkey;

/**
 * A credential whose answer was right (PasskeyCeremony), as core.app_user_passkey keeps it.
 */
final readonly class CheckedCredential
{
    /**
     * @param string $id   in base64url
     * @param string $json the credential, its counter up to date
     */
    public function __construct(
        public string $id,
        public string $json,
    ) {
    }
}
