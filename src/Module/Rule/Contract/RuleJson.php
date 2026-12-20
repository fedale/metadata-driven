<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

use App\Shared\Message\Message;

/**
 * A rule to and from its JSON shape, that of the workflows' conditions:
 *
 *     {"any": [
 *         {"var": "CURRENT_USER.roles", "op": "contains", "value": "ROLE_MANAGER"},
 *         {"all": [
 *             {"field": "status", "op": "in", "value": ["open", "review"]},
 *             {"field": "owner", "op": "eq", "value": {"var": "CURRENT_USER"}}
 *         ]}
 *     ]}
 *
 * Reading checks the shape only; whether the fields, variables, operators and values fit is the
 * validator's, against a schema.
 */
final class RuleJson
{
    /**
     * @throws InvalidRule
     */
    public static function decode(mixed $data): Rule
    {
        return self::node($data, '');
    }

    /**
     * @throws InvalidRule
     */
    public static function decodeString(string $json): Rule
    {
        try {
            $data = json_decode($json, true, 64, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidRule([new RuleProblem('', new Message('rule.malformed_json', 'The rule is no valid JSON.'))]);
        }

        return self::decode($data);
    }

    /**
     * @return array<string, mixed>
     */
    public static function encode(Rule $rule): array
    {
        if ($rule instanceof Group) {
            return [$rule->connector->value => array_map(self::encode(...), $rule->rules)];
        }
        if (!$rule instanceof Comparison) {
            throw new \LogicException(\sprintf('No JSON shape for a rule of class %s.', get_debug_type($rule)));
        }
        $data = [$rule->subject->variable ? 'var' : 'field' => $rule->subject->name, 'op' => $rule->operator->value];
        if (!$rule->operator->isUnary()) {
            $data['value'] = $rule->value instanceof Reference ? ['var' => $rule->value->name] : $rule->value;
        }

        return $data;
    }

    public static function encodeString(Rule $rule): string
    {
        return json_encode(self::encode($rule), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    private static function node(mixed $data, string $path): Rule
    {
        if (!\is_array($data) || array_is_list($data)) {
            throw self::malformed($path);
        }
        foreach (Connector::cases() as $connector) {
            if (\array_key_exists($connector->value, $data)) {
                $rules = $data[$connector->value];
                if (1 !== \count($data) || !\is_array($rules) || !array_is_list($rules)) {
                    throw self::malformed($path);
                }

                return new Group($connector, array_map(
                    static fn (mixed $nested, int $i): Rule => self::node($nested, ('' === $path ? '' : $path.'.').$i),
                    $rules,
                    array_keys($rules),
                ));
            }
        }

        return self::comparison($data, $path);
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function comparison(array $data, string $path): Comparison
    {
        $field = $data['field'] ?? null;
        $variable = $data['var'] ?? null;
        if (\is_string($field) === \is_string($variable) || !\is_string($data['op'] ?? null)
            || [] !== array_diff(array_keys($data), ['field', 'var', 'op', 'value'])) {
            throw self::malformed($path);
        }
        $operator = Operator::tryFrom($data['op'])
            ?? throw new InvalidRule([new RuleProblem($path, new Message('rule.unknown_operator', 'There is no operator "%operator%".', ['operator' => $data['op']]))]);
        $value = $data['value'] ?? null;
        if (\is_array($value) && !array_is_list($value)) {
            // A variable as the value: {"var": "CURRENT_USER"}.
            $name = $value['var'] ?? null;
            if (1 !== \count($value) || !\is_string($name)) {
                throw self::malformed($path);
            }
            $value = Reference::variable($name);
        }

        // Exactly one of the two is a string, checked above.
        $subject = match (true) {
            \is_string($field) => Reference::field($field),
            \is_string($variable) => Reference::variable($variable),
            default => throw self::malformed($path),
        };

        return new Comparison($subject, $operator, $value);
    }

    private static function malformed(string $path): InvalidRule
    {
        return new InvalidRule([new RuleProblem($path, new Message(
            'rule.malformed',
            'A rule is a group ({"all": [...]} or {"any": [...]}) or a comparison ({"field" or "var", "op", "value"}).',
        ))]);
    }
}
