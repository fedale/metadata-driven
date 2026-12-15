<?php

declare(strict_types=1);

namespace App\Module\Access\Contract\Policy;

use App\Module\Access\Contract\RecordAction;
use App\Module\Rule\Contract\VariableValues;

/**
 * The records an action reaches for whoever acts now (a member, an API key acting as its roles),
 * from the record policies of the roles giving it (docs/access.md, "Conditional permissions"):
 *
 * - no permission: no row;
 * - the super admin, the permission assigned directly, or a role giving it with no policy (or a
 *   policy with no item rule): every row;
 * - otherwise the rows any of the roles' item rules selects.
 *
 * The fields: every field when one of those roles leaves them free, else the union of their
 * lists. Rules run with the variables of now (variables()).
 */
interface RecordScopeInterface
{
    public function of(string $object, RecordAction $action): RecordScope;

    /**
     * The scope of whoever holds the role, and no one else: a workflow's step acting as a role.
     * No row when the role doesn't give the action.
     */
    public function ofRole(string $role, string $object, RecordAction $action): RecordScope;

    /**
     * The variables the scopes' rules run with: $CURRENT_USER and the others, of now.
     */
    public function variables(): VariableValues;
}
