<?php

declare(strict_types=1);

namespace App\Module\Access\Contract\Policy;

use App\Module\Rule\Contract\Rule;

/**
 * What one action reaches of an object's records for whoever acts now (RecordScopeInterface):
 * no row, every row, or the rows a rule selects (the item rules of their roles, any of them
 * enough); and the fields, null for every field.
 *
 * $policies are those of the roles giving the action (a role with none counts as an empty one,
 * which conditions nothing), in the order of their names: what a write checks one by one, as
 * a write passes when one role allows it all (its row, fields, validation; its presets apply).
 * None when no role stands between the principal and the action (the super admin, the
 * permission given directly, no one signed in): nothing to check.
 */
final readonly class RecordScope
{
    /**
     * @param list<string>|null  $fields
     * @param list<RecordPolicy> $policies
     */
    private function __construct(
        public bool $reachesRows,
        public ?Rule $rule,
        public ?array $fields,
        public array $policies,
    ) {
    }

    public static function none(): self
    {
        return new self(false, null, [], []);
    }

    /**
     * @param list<string>|null  $fields
     * @param list<RecordPolicy> $policies
     */
    public static function all(?array $fields = null, array $policies = []): self
    {
        return new self(true, null, $fields, $policies);
    }

    /**
     * @param list<string>|null  $fields
     * @param list<RecordPolicy> $policies
     */
    public static function rows(Rule $rule, ?array $fields = null, array $policies = []): self
    {
        return new self(true, $rule, $fields, $policies);
    }

    /**
     * Whether a write must be checked against the roles' policies: some role gives the action,
     * and none of them with no condition at all.
     */
    public function conditionsWrites(): bool
    {
        if (!$this->reachesRows || [] === $this->policies) {
            return false;
        }
        foreach ($this->policies as $policy) {
            if (null === $policy->itemRule && null === $policy->fields && null === $policy->validation && [] === $policy->presets) {
                return false;
            }
        }

        return true;
    }

    /** Every row: no condition to add to a query. */
    public function isUnrestricted(): bool
    {
        return $this->reachesRows && null === $this->rule;
    }

    public function allowsField(string $field): bool
    {
        return $this->reachesRows && (null === $this->fields || \in_array($field, $this->fields, true));
    }
}
