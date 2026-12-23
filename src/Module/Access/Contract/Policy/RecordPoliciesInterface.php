<?php

declare(strict_types=1);

namespace App\Module\Access\Contract\Policy;

use App\Module\Access\Contract\RecordAction;

/**
 * The record policies of the workspace's roles (docs/access.md, "Conditional permissions"),
 * stored next to its RBAC tables. They follow their role (renamed, deleted), their object and
 * fields (renamed, purged) and the permission they condition (taken from the role).
 */
interface RecordPoliciesInterface
{
    public function find(string $role, string $object, RecordAction $action): ?RecordPolicy;

    /**
     * @return list<RecordPolicy> the role's, by object then action
     */
    public function ofRole(string $role): array;

    /**
     * @return array<string, RecordPolicy> by role: every role's policy on the action
     */
    public function ofAction(string $object, RecordAction $action): array;

    /**
     * Stores the policy, the parts of its action only, and gives its role the action's
     * permission: custom is "allowed, with conditions".
     *
     * @throws \InvalidArgumentException no such role, no such object
     */
    public function save(RecordPolicy $policy): void;

    /**
     * Drops the policy: the role keeps the permission, allowed every row and field.
     */
    public function remove(string $role, string $object, RecordAction $action): void;

    /**
     * A variable's new name in every policy of the workspace: in the conditions, the validations
     * and the presets. For a provider whose variable changes name (a portal object renamed); left
     * as it was, a condition would name a variable no longer defined and fail.
     */
    public function renameVariable(string $from, string $to): void;

    /**
     * Whether the signed-in principal holds the action through a role with no policy on it (or
     * is the super admin): who may give the action, plain or with conditions, to a role. A
     * narrower right can't hand out a wider one, and two rules can't be compared for inclusion.
     */
    public function holdsUnconditionally(string $object, RecordAction $action): bool;

    /**
     * The same for the items assigned to someone (roles, permissions given directly), whoever is
     * signed in.
     *
     * @param list<string> $assigned
     */
    public function givenUnconditionally(array $assigned, string $object, RecordAction $action): bool;
}
