<?php

declare(strict_types=1);

namespace App\Module\User\Application\TwoFactor;

/**
 * An account's two-factor authentication, as its account page shows it.
 */
final readonly class TwoFactorStatus
{
    public function __construct(
        public bool $enabled,
        public ?\DateTimeImmutable $enabledAt,
        public int $backupCodesLeft,
        /** Whether it can be turned on at all (SECURITY_TOTP_KEY). */
        public bool $available,
    ) {
    }
}
