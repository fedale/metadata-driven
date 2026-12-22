<?php

declare(strict_types=1);

namespace App\Module\Portal\Domain\Model;

/**
 * What a link mailed to a portal identity is for, and how long it works. Each works once, and a
 * new link of an identity replaces its pending ones of any kind: only the last mail works.
 */
enum PortalLinkKind: string
{
    /** Access given from the back office: choose a password. */
    case Invitation = 'invitation';
    /** "Forgot your password?", or a reset sent from the back office. */
    case Reset = 'reset';
    /** The record's email changed: confirm the new address. */
    case Verification = 'verification';

    /**
     * @return non-empty-string a relative date for \DateTimeImmutable::modify()
     */
    public function lifetime(): string
    {
        return match ($this) {
            self::Invitation, self::Verification => '+7 days',
            self::Reset => '+1 hour',
        };
    }

    /** Whether opening it asks for a password (an invitation, a reset), or only confirms. */
    public function setsPassword(): bool
    {
        return self::Verification !== $this;
    }
}
