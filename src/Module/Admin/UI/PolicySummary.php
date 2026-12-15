<?php

declare(strict_types=1);

namespace App\Module\Admin\UI;

use App\Module\Access\Contract\Policy\RecordPolicy;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Record\Contract\RecordRuleSchemaInterface;
use App\Module\Rule\Contract\Reference;
use App\Module\Rule\Contract\RuleDescriberInterface;
use App\Module\Rule\Contract\RuleSchema;
use App\Module\Rule\Contract\RuleValidatorInterface;
use App\Module\Rule\Contract\SchemaField;
use App\Module\Rule\Contract\ValueType;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A record policy in a sentence, for the tooltip of its custom cell on the role's page, and the
 * schemas its rules are checked against: a rule naming a field purged since fits no more, and
 * its cell says so.
 */
final class PolicySummary
{
    public function __construct(
        private readonly RecordRuleSchemaInterface $schemas,
        private readonly RuleDescriberInterface $describer,
        private readonly RuleValidatorInterface $validator,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @return array{summary: string, invalid: bool}
     */
    public function of(RecordPolicy $policy, ObjectDefinitionDto $object): array
    {
        $schema = $this->schemas->of($object);
        $rows = self::forRows($schema);
        $parts = [];
        $invalid = false;
        if (null !== $policy->itemRule) {
            $parts[] = $this->translator->trans('admin.roles.policy.rows', ['%rule%' => $this->describer->describe($policy->itemRule, $rows)]);
            $invalid = [] !== $this->validator->problems($policy->itemRule, $rows);
        }
        if (null !== $policy->fields) {
            $parts[] = $this->translator->trans('admin.roles.policy.fields', ['%fields%' => $this->labels($policy->fields, $object)]);
        }
        if (null !== $policy->validation) {
            $parts[] = $this->translator->trans('admin.roles.policy.validation', ['%rule%' => $this->describer->describe($policy->validation, $schema)]);
            $invalid = $invalid || [] !== $this->validator->problems($policy->validation, $schema);
        }
        if ([] !== $policy->presets) {
            $parts[] = $this->translator->trans('admin.roles.policy.presets', ['%fields%' => $this->labels(array_keys($policy->presets), $object)]);
        }
        if ([] === $parts) {
            $parts[] = $this->translator->trans('admin.roles.policy.empty');
        }
        if ($invalid) {
            array_unshift($parts, $this->translator->trans('admin.roles.policy.invalid'));
        }

        return ['summary' => implode(' · ', $parts), 'invalid' => $invalid];
    }

    /**
     * What a rule choosing rows may name: the object's fields but its lists (tags), which have no
     * SQL to select rows with (SqlRuleCompiler), and the variables.
     */
    public static function forRows(RuleSchema $schema): RuleSchema
    {
        return new RuleSchema(
            array_values(array_filter($schema->fields, static fn (SchemaField $field): bool => ValueType::List !== $field->type)),
            array_values($schema->variables),
        );
    }

    /**
     * A preset's value as the page shows it back: a literal as it is, a variable as $NAME.
     */
    public static function presetText(mixed $value): string
    {
        return match (true) {
            $value instanceof Reference => '$'.$value->name,
            \is_bool($value) => $value ? 'true' : 'false',
            \is_scalar($value) => (string) $value,
            default => '',
        };
    }

    /**
     * @param list<string> $fields
     */
    private function labels(array $fields, ObjectDefinitionDto $object): string
    {
        if ([] === $fields) {
            return $this->translator->trans('admin.roles.policy.no_field');
        }

        return implode(', ', array_map(static fn (string $name): string => $object->hasField($name) ? $object->field($name)->label : $name, $fields));
    }
}
