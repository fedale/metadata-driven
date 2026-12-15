<?php

declare(strict_types=1);

namespace App\Module\Record\Application;

use App\Module\Access\Contract\Policy\RecordPolicy;
use App\Module\Access\Contract\Policy\RecordScopeInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Record\Contract\Dto\RecordInput;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\Exception\RecordValidationFailed;
use App\Module\Record\Contract\RecordRuleSchemaInterface;
use App\Module\Rule\Contract\InvalidRule;
use App\Module\Rule\Contract\Reference;
use App\Module\Rule\Contract\Rule;
use App\Module\Rule\Contract\RuleDescriberInterface;
use App\Module\Rule\Contract\RuleEvaluatorInterface;
use App\Shared\Message\Message;

/**
 * The record policies of whoever writes now, on a write (docs/access.md, "Conditional
 * permissions"): a write passes when one of the roles giving the action allows it all, its
 * policies tried in the order of the roles' names.
 *
 * - **Edit and Delete**: the stored row must match the role's rows (a row matching none can't be
 *   touched). An edit must match them again after the write (decision 5: no editing a row out of
 *   one's own reach).
 * - **Create and Edit**: every field the user's input changes is in the role's list (a value a
 *   workflow or a preset sets is the system's, not the user's), and the record after the write
 *   matches the role's validation.
 * - **Presets** fill the fields the input leaves empty (on an edit, those still empty in the
 *   record too: decision 6), the presets of every role allowing the write, the first role's
 *   when two preset one field. They come before the defaults and the validation.
 *
 * Rules are evaluated in PHP on the record's values (RuleEvaluatorInterface, which agrees with
 * the SQL of the read scopes); a rule that can't be evaluated (a field gone) fails, closed.
 * Who writes is FieldAccess's whoever: with no one signed in, nothing is checked.
 */
final readonly class RecordWritePolicies
{
    public function __construct(
        private FieldAccess $fields,
        private RecordScopeInterface $scopes,
        private RecordRuleSchemaInterface $schemas,
        private RuleEvaluatorInterface $evaluator,
        private RuleDescriberInterface $describer,
    ) {
    }

    /**
     * The policies the write is checked against: null for none to check (no role stands between
     * the writer and the action, one role allows it with no condition, or no permission at all:
     * the object's gate is the callers', canRecords()). For an edit or a delete, those whose rows
     * the stored record is in: none means the writer may not touch it.
     *
     * @return list<RecordPolicy>|null
     */
    public function of(ObjectDefinitionDto $object, RecordAction $action, ?RecordOutput $stored = null): ?array
    {
        $scope = $this->fields->scope($object, $action);
        if (!$scope->conditionsWrites()) {
            return null;
        }
        if (null === $stored) {
            return $scope->policies;
        }

        return array_values(array_filter($scope->policies, fn (RecordPolicy $policy): bool => $this->holds($object, $policy->itemRule, $stored->values)));
    }

    /**
     * Whether whoever writes now may make the action on the stored record at all: the record
     * page's Edit and Delete.
     */
    public function permits(ObjectDefinitionDto $object, RecordAction $action, RecordOutput $stored): bool
    {
        return [] !== ($this->of($object, $action, $stored) ?? [true]);
    }

    /**
     * The input with the presets of the policies set on the fields it leaves empty, and on an
     * edit only those empty in the stored record as well.
     *
     * @param list<RecordPolicy> $policies
     */
    public function withPresets(RecordInput $input, array $policies, ?RecordOutput $stored): RecordInput
    {
        $values = $input->values;
        $variables = null;
        foreach ($policies as $policy) {
            foreach ($policy->presets as $field => $preset) {
                if (!self::isEmpty($values[$field] ?? null) || (null !== $stored && !self::isEmpty($stored->values[$field] ?? null))) {
                    continue;
                }
                if ($preset instanceof Reference) {
                    $variables ??= $this->scopes->variables();
                    $preset = $variables->get($preset->name);
                }
                if (!self::isEmpty($preset)) {
                    $values[$field] = $preset;
                }
            }
        }

        return $values === $input->values ? $input : new RecordInput($input->objectName, $values);
    }

    /**
     * Refuses the write unless one policy allows it all.
     *
     * @param list<RecordPolicy>   $policies
     * @param list<string>         $changed  the fields the user's input changes
     * @param array<string, mixed> $after    the record's values after the write
     * @param bool                 $edit     whether the record must still be in the policy's rows
     *
     * @throws RecordValidationFailed the reasons the first policy refuses it
     */
    public function assertAllowed(ObjectDefinitionDto $object, array $policies, array $changed, array $after, bool $edit): void
    {
        $first = null;
        foreach ($policies as $policy) {
            $errors = $this->refusals($object, $policy, $changed, $after, $edit);
            if ([] === $errors) {
                return;
            }
            $first ??= $errors;
        }

        throw new RecordValidationFailed($object->name, $first ?? [RecordValidationFailed::GLOBAL_ERRORS => [new Message('record.value.policy_row', 'Your role may not change this record.')]]);
    }

    /**
     * @param list<string>         $changed
     * @param array<string, mixed> $after
     *
     * @return array<string, list<Message>>
     */
    private function refusals(ObjectDefinitionDto $object, RecordPolicy $policy, array $changed, array $after, bool $edit): array
    {
        $errors = [];
        foreach ($changed as $field) {
            if (null !== $policy->fields && !\in_array($field, $policy->fields, true)) {
                $errors[$field][] = new Message('record.value.restricted', 'You may not change this field.');
            }
        }
        if ($edit && !$this->holds($object, $policy->itemRule, $after)) {
            $errors[RecordValidationFailed::GLOBAL_ERRORS][] = new Message('record.value.policy_leaves', 'After this change you could no longer edit the record: it would leave the records your role may edit.');
        }
        if (null !== $policy->validation && !$this->holds($object, $policy->validation, $after)) {
            $errors[RecordValidationFailed::GLOBAL_ERRORS][] = new Message('record.value.policy_validation', 'The record must match the conditions of your role: %rule%.', ['%rule%' => $this->describe($object, $policy->validation)]);
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function holds(ObjectDefinitionDto $object, ?Rule $rule, array $values): bool
    {
        if (null === $rule) {
            return true;
        }
        try {
            return $this->evaluator->holds($rule, $values, $this->schemas->of($object), $this->scopes->variables());
        } catch (InvalidRule|\UnexpectedValueException) {
            // A field gone since, or a value of another type: the rule doesn't hold.
            return false;
        }
    }

    private function describe(ObjectDefinitionDto $object, Rule $rule): string
    {
        try {
            return $this->describer->describe($rule, $this->schemas->of($object));
        } catch (InvalidRule) {
            return '—';
        }
    }

    private static function isEmpty(mixed $value): bool
    {
        return null === $value || '' === $value || [] === $value;
    }
}
