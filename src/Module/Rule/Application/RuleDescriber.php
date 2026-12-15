<?php

declare(strict_types=1);

namespace App\Module\Rule\Application;

use App\Module\Rule\Contract\Comparison;
use App\Module\Rule\Contract\Connector;
use App\Module\Rule\Contract\Group;
use App\Module\Rule\Contract\Operator;
use App\Module\Rule\Contract\Reference;
use App\Module\Rule\Contract\Rule;
use App\Module\Rule\Contract\RuleDescriberInterface;
use App\Module\Rule\Contract\RuleSchema;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Status is one of Open, Review, or (Amount is at most 1000 and Owner is Current user)": the
 * fields by their labels, the choices by theirs, a nested group in brackets.
 */
final class RuleDescriber implements RuleDescriberInterface
{
    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    public function describe(Rule $rule, RuleSchema $schema): string
    {
        return $this->node($rule, $schema, false);
    }

    private function node(Rule $rule, RuleSchema $schema, bool $nested): string
    {
        if ($rule instanceof Group) {
            if ([] === $rule->rules) {
                return $this->translator->trans(Connector::All === $rule->connector ? 'rule.describe.always' : 'rule.describe.never');
            }
            if (1 === \count($rule->rules)) {
                return $this->node($rule->rules[0], $schema, $nested);
            }
            $joiner = ' '.$this->translator->trans(Connector::All === $rule->connector ? 'rule.describe.and' : 'rule.describe.or').' ';
            $text = implode($joiner, array_map(fn (Rule $child): string => $this->node($child, $schema, true), $rule->rules));

            return $nested ? '('.$text.')' : $text;
        }
        if (!$rule instanceof Comparison) {
            throw new \LogicException(\sprintf('No description for a rule of class %s.', get_debug_type($rule)));
        }

        return $this->comparison($rule, $schema);
    }

    private function comparison(Comparison $comparison, RuleSchema $schema): string
    {
        $subject = $this->reference($comparison->subject, $schema);
        $operator = $this->translator->trans('rule.describe.operator.'.$comparison->operator->value);
        if ($comparison->operator->isUnary()) {
            return $subject.' '.$operator;
        }
        $field = $comparison->subject->variable ? null : ($schema->fields[$comparison->subject->name] ?? null);
        $choices = null === $field ? [] : $field->choices;
        $value = $comparison->value;
        $text = match (true) {
            $value instanceof Reference => $this->reference($value, $schema),
            Operator::Between === $comparison->operator && \is_array($value) => $this->translator->trans('rule.describe.between', [
                '%low%' => $this->literal(array_values($value)[0] ?? null, $choices),
                '%high%' => $this->literal(array_values($value)[1] ?? null, $choices),
            ]),
            \is_array($value) => implode(', ', array_map(fn (mixed $item): string => $this->literal($item, $choices), $value)),
            default => $this->literal($value, $choices),
        };

        return $subject.' '.$operator.' '.$text;
    }

    private function reference(Reference $reference, RuleSchema $schema): string
    {
        if ($reference->variable) {
            $definition = $schema->variables[$reference->name] ?? null;

            return null === $definition ? '$'.$reference->name : $this->translator->trans($definition->label);
        }

        return isset($schema->fields[$reference->name]) ? $schema->fields[$reference->name]->label : $reference->name;
    }

    /**
     * @param array<string, string> $choices
     */
    private function literal(mixed $value, array $choices): string
    {
        return match (true) {
            \is_bool($value) => $this->translator->trans($value ? 'rule.describe.yes' : 'rule.describe.no'),
            \is_string($value) && isset($choices[$value]) => $choices[$value],
            \is_string($value) => '"'.$value.'"',
            \is_int($value) || \is_float($value) => (string) $value,
            default => '—',
        };
    }
}
