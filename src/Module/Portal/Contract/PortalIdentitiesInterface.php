<?php

declare(strict_types=1);

namespace App\Module\Portal\Contract;

use App\Module\Portal\Contract\Dto\PortalIdentityView;

/**
 * The current workspace's portal identities and portal objects, for the modules acting for a
 * portal user (the API's applications).
 */
interface PortalIdentitiesInterface
{
    /**
     * The route requirement of a portal object's name in /portal/<object>/…: not one of the
     * portal's own addresses (/portal/login, /portal/link/<token>).
     */
    public const string OBJECT_REQUIREMENT = '(?!(?:login|link)$)[a-z][a-z0-9_]*';

    /**
     * The identity of "portal:<id>" if it may act: active, its object still a portal object;
     * null otherwise (deactivated, removed, invited only, not a portal identifier).
     */
    public function active(string $identifier): ?PortalIdentityView;

    /**
     * @return array<string, string> the portal objects, name => label (in the reader's language)
     */
    public function objects(): array;

    /**
     * The name of the person: their record's label, as the history names them (null when the
     * record has none, or is gone). For the claims of an OpenID Connect client, read where no
     * one is signed in (the token and user info endpoints): no read scope applies.
     */
    public function name(PortalIdentityView $identity): ?string;
}
