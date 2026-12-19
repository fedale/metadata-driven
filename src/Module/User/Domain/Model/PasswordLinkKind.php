<?php

declare(strict_types=1);

namespace App\Module\User\Domain\Model;

/**
 * What a link to choose a password is for: a reset asked for on the sign-in page, or the welcome
 * link of an account an admin created (docs/internal/user-creation-plan.md). Kept in
 * core.app_user_password_reset.kind.
 */
enum PasswordLinkKind: string
{
    case Reset = 'reset';
    case Welcome = 'welcome';

    /**
     * How long the link works: an hour for a reset, asked for by the person now; a week for a
     * welcome, which waits for the person to read the email.
     */
    public function lifetime(): string
    {
        return match ($this) {
            self::Reset => '+1 hour',
            self::Welcome => '+7 days',
        };
    }
}
