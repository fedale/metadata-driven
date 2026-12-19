<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure\Security\TwoFactor;

use App\Module\User\Application\TwoFactor\TwoFactorManager;
use App\Module\User\Infrastructure\Security\SecurityUser;
use Scheb\TwoFactorBundle\Security\TwoFactor\Backup\BackupCodeManagerInterface;

/**
 * The backup codes for scheb/2fa-bundle (scheb_2fa.yaml), in core.app_user_backup_code: a code is used
 * as it is checked, in one statement, so that two requests with the same code never both pass.
 * The bundle's invalidate step then has nothing left to do.
 */
final class BackupCodeManager implements BackupCodeManagerInterface
{
    public function __construct(
        private readonly TwoFactorManager $twoFactor,
    ) {
    }

    public function isBackupCode(object $user, string $code): bool
    {
        return $user instanceof SecurityUser && $user->isTotpAuthenticationEnabled()
            && $this->twoFactor->checkBackupCode($user->getId(), $code);
    }

    public function invalidateBackupCode(object $user, string $code): void
    {
    }
}
