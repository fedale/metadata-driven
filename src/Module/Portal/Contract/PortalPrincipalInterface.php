<?php

declare(strict_types=1);

namespace App\Module\Portal\Contract;

/**
 * Whoever acts as a portal user: signed in to their portal (PortalUser), or an application they
 * allowed calling the API for them. Its identifier is "portal:<id>"; what it may do is its
 * identity's portal roles; $MY_RECORD.<object> is its record.
 */
interface PortalPrincipalInterface
{
    /** The portal object whose portal it belongs to. */
    public function portalObject(): string;

    /** The id of its record, of portalObject(). */
    public function portalRecordId(): string;
}
