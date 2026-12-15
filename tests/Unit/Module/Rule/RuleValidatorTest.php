<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Rule;

use App\Module\Rule\Application\RuleValidator;
use App\Module\Rule\Contract\InvalidRule;
use App\Module\Rule\Contract\RuleJson;
use App\Module\Rule\Contract\RuleProblem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RuleValidatorTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function valid(): iterable
    {
        yield 'text' => [['field' => 'title', 'op' => 'contains', 'value' => 'printer']];
        yield 'choice in' => [['field' => 'status', 'op' => 'in', 'value' => ['open', 'review']]];
        yield 'id and the current user' => [['field' => 'owner', 'op' => 'eq', 'value' => ['var' => 'CURRENT_USER']]];
        yield 'number between' => [['field' => 'amount', 'op' => 'between', 'value' => [10, '20.5']]];
        yield 'number and a variable' => [['field' => 'amount', 'op' => 'lte', 'value' => ['var' => 'LIMIT']]];
        yield 'boolean' => [['field' => 'urgent', 'op' => 'eq', 'value' => true]];
        yield 'date and today' => [['field' => 'due', 'op' => 'lt', 'value' => ['var' => 'TODAY']]];
        yield 'moment' => [['field' => 'opened_at', 'op' => 'gte', 'value' => '2026-12-01T08:00:00+01:00']];
        yield 'time' => [['field' => 'slot', 'op' => 'lt', 'value' => '12:30']];
        yield 'list contains' => [['field' => 'tags', 'op' => 'contains', 'value' => 'vip']];
        yield 'the user\'s roles' => [['var' => 'CURRENT_USER.roles', 'op' => 'contains', 'value' => 'ROLE_SALES']];
        yield 'in the user\'s roles' => [['field' => 'title', 'op' => 'in', 'value' => ['var' => 'CURRENT_USER.roles']]];
        yield 'empty' => [['field' => 'due', 'op' => 'empty']];
        yield 'groups' => [['any' => [['all' => []], ['field' => 'urgent', 'op' => 'neq', 'value' => 'false']]]];
    }

    /**
     * @param array<string, mixed> $rule
     */
    #[DataProvider('valid')]
    public function testAcceptsARuleThatFits(array $rule): void
    {
        self::assertSame([], (new RuleValidator())->problems(RuleJson::decode($rule), RuleSchemas::tickets()));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function invalid(): iterable
    {
        yield 'an unknown field' => [['field' => 'price', 'op' => 'eq', 'value' => 1], '', 'rule.unknown_field'];
        yield 'an unknown variable' => [['var' => 'CURRENT_TEAM', 'op' => 'empty'], '', 'rule.unknown_variable'];
        yield 'an unknown variable as the value' => [['field' => 'owner', 'op' => 'eq', 'value' => ['var' => 'BOSS']], '', 'rule.unknown_variable'];
        yield 'an operator of another type' => [['field' => 'urgent', 'op' => 'gt', 'value' => true], '', 'rule.operator_not_allowed'];
        yield 'contains on a choice' => [['field' => 'status', 'op' => 'contains', 'value' => 'op'], '', 'rule.operator_not_allowed'];
        yield 'a value to empty' => [['field' => 'due', 'op' => 'empty', 'value' => '2026-01-01'], '', 'rule.no_value'];
        yield 'no value' => [['field' => 'title', 'op' => 'eq'], '', 'rule.value_invalid'];
        yield 'a list to eq' => [['field' => 'title', 'op' => 'eq', 'value' => ['a']], '', 'rule.value_invalid'];
        yield 'text for a number' => [['field' => 'amount', 'op' => 'gt', 'value' => 'ten'], '', 'rule.value_invalid'];
        yield 'no date' => [['field' => 'due', 'op' => 'eq', 'value' => '2026-02-30'], '', 'rule.value_invalid'];
        yield 'no time' => [['field' => 'slot', 'op' => 'eq', 'value' => '25:00'], '', 'rule.value_invalid'];
        yield 'contains nothing' => [['field' => 'title', 'op' => 'contains', 'value' => ''], '', 'rule.value_missing'];
        yield 'in no list' => [['field' => 'status', 'op' => 'in', 'value' => 'open'], '', 'rule.value_list'];
        yield 'in an empty list' => [['field' => 'status', 'op' => 'in', 'value' => []], '', 'rule.value_list'];
        yield 'between three' => [['field' => 'amount', 'op' => 'between', 'value' => [1, 2, 3]], '', 'rule.value_pair'];
        yield 'between a variable' => [['field' => 'amount', 'op' => 'between', 'value' => ['var' => 'LIMIT']], '', 'rule.variable_incompatible'];
        yield 'a date and a moment' => [['field' => 'due', 'op' => 'lt', 'value' => ['var' => 'NOW']], '', 'rule.variable_incompatible'];
        yield 'a number and the user' => [['field' => 'amount', 'op' => 'eq', 'value' => ['var' => 'CURRENT_USER']], '', 'rule.variable_incompatible'];
        yield 'deep inside' => [['all' => [['field' => 'title', 'op' => 'empty'], ['any' => [['field' => 'amount', 'op' => 'eq', 'value' => 'x']]]]], '1.0', 'rule.value_invalid'];
        yield 'too deep' => [['all' => [['all' => [['all' => [['all' => [['all' => [['all' => []]]]]]]]]]]], '0.0.0.0.0', 'rule.too_deep'];
    }

    /**
     * @param array<string, mixed> $rule
     */
    #[DataProvider('invalid')]
    public function testSaysWhatDoesNotFitAndWhere(array $rule, string $path, string $key): void
    {
        $problems = (new RuleValidator())->problems(RuleJson::decode($rule), RuleSchemas::tickets());

        self::assertSame([[$path, $key]], array_map(static fn (RuleProblem $problem): array => [$problem->path, $problem->message->key], $problems));
    }

    public function testReportsEveryProblemAtOnce(): void
    {
        $rule = RuleJson::decode(['all' => [
            ['field' => 'price', 'op' => 'eq', 'value' => 1],
            ['field' => 'title', 'op' => 'contains', 'value' => 'ok'],
            ['field' => 'amount', 'op' => 'gt', 'value' => 'ten'],
        ]]);

        $this->expectException(InvalidRule::class);
        $this->expectExceptionMessage('0: There is no field "price". 2: The value given to "amount" does not fit its type.');

        (new RuleValidator())->assertValid($rule, RuleSchemas::tickets());
    }
}
