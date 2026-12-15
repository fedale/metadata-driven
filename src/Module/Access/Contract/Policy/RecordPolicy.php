<?php

declare(strict_types=1);

namespace App\Module\Access\Contract\Policy;

use App\Module\Access\Contract\RecordAction;
use App\Module\Rule\Contract\Reference;
use App\Module\Rule\Contract\Rule;

/**
 * The conditions a role puts on one action on one object's records: the orange, custom cell of
 * its permission grid. The role holds the action's permission as well (custom is "allowed, with
 * conditions"); a role holding it without a policy is allowed every row and field.
 *
 * Which parts apply depends on the action (forAction()): there is no row yet to test on create,
 * and no field to choose on delete or share. A part left null puts no condition.
 */
final readonly class RecordPolicy
{
    /**
     * @param Rule|null                      $itemRule   the rows the action reaches (read, update, delete, share)
     * @param list<string>|null              $fields     the fields it reaches (read, create, update); null for all
     * @param Rule|null                      $validation what the values written must match (create, update)
     * @param array<string, mixed|Reference> $presets    field => the value a write gives it, a literal or a
     *                                                   variable (create, update)
     */
    public function __construct(
        public string $role,
        public string $object,
        public RecordAction $action,
        public ?Rule $itemRule = null,
        public ?array $fields = null,
        public ?Rule $validation = null,
        public array $presets = [],
    ) {
    }

    /**
     * The policy keeping only the parts its action has.
     */
    public function forAction(): self
    {
        $parts = PolicyPart::of($this->action);

        return new self(
            $this->role,
            $this->object,
            $this->action,
            \in_array(PolicyPart::ItemRule, $parts, true) ? $this->itemRule : null,
            \in_array(PolicyPart::Fields, $parts, true) ? $this->fields : null,
            \in_array(PolicyPart::Validation, $parts, true) ? $this->validation : null,
            \in_array(PolicyPart::Presets, $parts, true) ? $this->presets : [],
        );
    }
}
