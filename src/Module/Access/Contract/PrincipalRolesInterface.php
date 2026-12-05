<?php

declare(strict_types=1);

namespace App\Module\Access\Contract;

/**
 * Who acts in a workspace without being one of its members, with roles of its own: an API key,
 * as "api-key:<id>" (the Api module). AccessCheckerInterface::userHolds() and userCanGrant() read
 * its roles instead of RBAC assignments: a workflow run by a key's write checks its steps against
 * the key's role, as against a member's. Implementations carry the tag TAG.
 */
interface PrincipalRolesInterface
{
    public const string TAG = 'app.principal_roles';

    /**
     * Its roles now, an empty list when it may act no more (a key revoked); null for an
     * identifier that is none of this provider's (a member's email).
     *
     * @return list<string>|null
     */
    public function rolesOf(string $identifier): ?array;
}
