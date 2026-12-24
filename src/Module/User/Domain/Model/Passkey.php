<?php

declare(strict_types=1);

namespace App\Module\User\Domain\Model;

use Symfony\Component\Uid\Uuid;

/**
 * A passkey of an account: the public half of a key that never leaves the device, or the password
 * manager, that made it.
 */
final readonly class Passkey
{
    public const int NAME_LENGTH = 100;

    /**
     * @param string $credentialId the credential's id, in base64url
     * @param string $credential   the credential as the WebAuthn library writes it, in JSON
     */
    public function __construct(
        public Uuid $id,
        public Uuid $userId,
        public string $credentialId,
        public string $credential,
        public string $name,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $lastUsedAt = null,
    ) {
    }
}
