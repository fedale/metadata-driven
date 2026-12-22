<?php

declare(strict_types=1);

namespace App\Module\Portal\Domain\Model;

/**
 * Where a portal identity stands, as the back office shows it.
 */
enum PortalIdentityStatus: string
{
    /** Given access, its password not chosen yet: the invitation's link is pending. */
    case Invited = 'invited';
    /** May sign in. */
    case Active = 'active';
    /** May not sign in until activated again; its password is kept. */
    case Deactivated = 'deactivated';
}
