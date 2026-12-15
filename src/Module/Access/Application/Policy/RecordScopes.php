<?php

declare(strict_types=1);

namespace App\Module\Access\Application\Policy;

use App\Module\Access\Application\ActingPrincipal;
use App\Module\Access\Application\RoleHierarchy;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Access\Contract\Policy\RecordPolicy;
use App\Module\Access\Contract\Policy\RecordScope;
use App\Module\Access\Contract\Policy\RecordScopeInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Rule\Contract\Group;
use App\Module\Rule\Contract\RuleVariablesInterface;
use App\Module\Rule\Contract\VariableValues;
use Fedale\RbacBundle\Contract\AccessManagerInterface;
use Fedale\RbacBundle\Contract\ItemStorageInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The scopes of the principal acting now, from the record policies of the roles they hold (down
 * the hierarchy) that give the action themselves. Remembered for the request, per principal (a
 * workflow may act as someone else meanwhile), and forgotten between requests.
 */
final class RecordScopes implements RecordScopeInterface, ResetInterface
{
    /** @var array<string, RecordScope> */
    private array $scopes = [];

    /** @var array<string, VariableValues> by principal */
    private array $variables = [];

    public function __construct(
        private readonly AccessManagerInterface $access,
        private readonly ItemStorageInterface $items,
        private readonly RoleHierarchy $hierarchy,
        private readonly ActingPrincipal $principal,
        private readonly RecordPoliciesInterface $policies,
        private readonly RuleVariablesInterface $ruleVariables,
    ) {
    }

    public function of(string $object, RecordAction $action): RecordScope
    {
        $key = \sprintf('%s %s.%s', $this->principal->identifier() ?? '', $object, $action->value);

        return $this->scopes[$key] ??= $this->scope($object, $action, null);
    }

    public function ofRole(string $role, string $object, RecordAction $action): RecordScope
    {
        // "@" can't start a principal's identifier (an email, "api-key:…"): no key is shared.
        $key = \sprintf('@%s %s.%s', $role, $object, $action->value);

        return $this->scopes[$key] ??= null === $this->items->getItem($role) ? RecordScope::none() : $this->scope($object, $action, $role);
    }

    public function variables(): VariableValues
    {
        return $this->variables[$this->principal->identifier() ?? ''] ??= $this->ruleVariables->values();
    }

    public function reset(): void
    {
        $this->scopes = [];
        $this->variables = [];
    }

    /**
     * @param string|null $role the role acting, null for the principal
     */
    private function scope(string $object, RecordAction $action, ?string $role): RecordScope
    {
        $permission = Permissions::record($object, $action);
        // A role's permission is told by the roles below (the loop): can() is the principal's.
        if (null === $role && !$this->access->can($permission)) {
            return RecordScope::none();
        }
        $assigned = null === $role ? $this->principal->assigned() : [$role];
        $roles = $this->hierarchy->expand($assigned);
        // No role, so no policy, stands between them and the permission. can() is true without
        // either for a workflow allowed the action as a role: it is that role's to condition
        // (WorkflowEngine), not a member's.
        if (\in_array($permission, $assigned, true) || \in_array(Permissions::SUPER_ADMIN_ROLE, $roles, true)) {
            return RecordScope::all();
        }
        $policies = $this->policies->ofAction($object, $action);
        $rules = [];
        $fields = [];
        $everyRow = false;
        $everyField = false;
        $granting = 0;
        $conditions = [];
        foreach ($roles as $held) {
            if (!\in_array($permission, $this->items->getChildren($held), true)) {
                continue;
            }
            ++$granting;
            $policy = $policies[$held] ?? null;
            $conditions[] = $policy?->forAction() ?? new RecordPolicy($held, $object, $action);
            if (null === $policy?->itemRule) {
                $everyRow = true;
            } else {
                $rules[] = $policy->itemRule;
            }
            if (null === $policy?->fields) {
                $everyField = true;
            } else {
                $fields = [...$fields, ...$policy->fields];
            }
        }
        // A role giving no such permission reaches nothing. A principal allowed by no role of
        // theirs is a workflow acting as a role (see above): every row.
        if (0 === $granting) {
            return null === $role ? RecordScope::all() : RecordScope::none();
        }
        $fields = $everyField ? null : array_values(array_unique($fields));
        if ($everyRow) {
            return RecordScope::all($fields, $conditions);
        }

        return RecordScope::rows(1 === \count($rules) ? $rules[0] : Group::any($rules), $fields, $conditions);
    }
}
