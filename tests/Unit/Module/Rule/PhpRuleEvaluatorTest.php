<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Rule;

use App\Module\Rule\Application\PhpRuleEvaluator;
use App\Module\Rule\Contract\RuleJson;
use App\Module\Rule\Contract\VariableValues;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PhpRuleEvaluatorTest extends TestCase
{
    private const string LENA = '0193f4a2-7c1e-7d3a-9b2f-1a2b3c4d5e6f';

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>, bool}>
     */
    public static function cases(): iterable
    {
        $ticket = ['title' => 'Printer jammed', 'status' => 'open', 'owner' => strtoupper(self::LENA), 'amount' => '120.50', 'urgent' => false,
            'due' => new \DateTimeImmutable('2026-12-20'), 'opened_at' => '2026-12-15 09:30:00+01:00', 'slot' => '09:00:00', 'tags' => ['vip', 'hardware']];

        yield 'text is case-sensitive' => [['field' => 'title', 'op' => 'eq', 'value' => 'printer jammed'], $ticket, false];
        yield 'contains ignores case' => [['field' => 'title', 'op' => 'contains', 'value' => 'PRINTER'], $ticket, true];
        yield 'starts with' => [['field' => 'title', 'op' => 'starts_with', 'value' => 'print'], $ticket, true];
        yield 'ends with' => [['field' => 'title', 'op' => 'ends_with', 'value' => 'JAMMED'], $ticket, true];
        yield 'choice in' => [['field' => 'status', 'op' => 'in', 'value' => ['open', 'review']], $ticket, true];
        yield 'an id ignores case' => [['field' => 'owner', 'op' => 'eq', 'value' => ['var' => 'CURRENT_USER']], $ticket, true];
        yield 'numbers as numbers' => [['field' => 'amount', 'op' => 'gt', 'value' => 99], $ticket, true];
        yield 'number between' => [['field' => 'amount', 'op' => 'between', 'value' => [100, '120.5']], $ticket, true];
        yield 'number to a variable' => [['field' => 'amount', 'op' => 'lte', 'value' => ['var' => 'LIMIT']], $ticket, true];
        yield 'boolean from text' => [['field' => 'urgent', 'op' => 'eq', 'value' => 'false'], $ticket, true];
        yield 'a date object' => [['field' => 'due', 'op' => 'gte', 'value' => ['var' => 'TODAY']], $ticket, true];
        yield 'moments across zones' => [['field' => 'opened_at', 'op' => 'eq', 'value' => '2026-12-15T08:30:00Z'], $ticket, true];
        yield 'a time without seconds' => [['field' => 'slot', 'op' => 'eq', 'value' => '09:00'], $ticket, true];
        yield 'a list has an item' => [['field' => 'tags', 'op' => 'contains', 'value' => 'vip'], $ticket, true];
        yield 'a list item is exact' => [['field' => 'tags', 'op' => 'contains', 'value' => 'VIP'], $ticket, false];
        yield 'a list has not' => [['field' => 'tags', 'op' => 'not_contains', 'value' => 'billing'], $ticket, true];

        // A missing field: only the negative operators hold.
        yield 'missing, eq' => [['field' => 'title', 'op' => 'eq', 'value' => 'x'], [], false];
        yield 'missing, neq' => [['field' => 'title', 'op' => 'neq', 'value' => 'x'], [], true];
        yield 'missing, not_contains' => [['field' => 'title', 'op' => 'not_contains', 'value' => 'x'], [], true];
        yield 'missing, lt' => [['field' => 'amount', 'op' => 'lt', 'value' => 1], [], false];
        yield 'missing, in' => [['field' => 'status', 'op' => 'in', 'value' => ['open']], [], false];
        yield 'missing, empty' => [['field' => 'due', 'op' => 'empty'], [], true];
        yield 'an empty text is empty' => [['field' => 'title', 'op' => 'empty'], ['title' => ''], true];
        yield 'an empty list is empty' => [['field' => 'tags', 'op' => 'empty'], ['tags' => []], true];
        yield 'not empty' => [['field' => 'tags', 'op' => 'not_empty'], $ticket, true];

        // The context: the same answer for any record.
        yield 'the user\'s roles' => [['var' => 'CURRENT_USER.roles', 'op' => 'contains', 'value' => 'ROLE_SALES'], [], true];
        yield 'a role the user hasn\'t' => [['var' => 'CURRENT_USER.roles', 'op' => 'contains', 'value' => 'ROLE_ADMIN'], [], false];
        yield 'in the user\'s roles' => [['field' => 'title', 'op' => 'in', 'value' => ['var' => 'CURRENT_USER.roles']], ['title' => 'ROLE_SALES'], true];

        yield 'all of nothing holds' => [['all' => []], [], true];
        yield 'any of nothing doesn\'t' => [['any' => []], [], false];
        yield 'or' => [['any' => [['field' => 'status', 'op' => 'eq', 'value' => 'closed'], ['field' => 'urgent', 'op' => 'eq', 'value' => false]]], $ticket, true];
        yield 'and' => [['all' => [['field' => 'status', 'op' => 'eq', 'value' => 'closed'], ['field' => 'urgent', 'op' => 'eq', 'value' => false]]], $ticket, false];
    }

    /**
     * @param array<string, mixed> $rule
     * @param array<string, mixed> $record
     */
    #[DataProvider('cases')]
    public function testHoldsAsItShould(array $rule, array $record, bool $holds): void
    {
        $variables = VariableValues::of([
            'CURRENT_USER' => self::LENA,
            'CURRENT_USER.roles' => ['ROLE_SALES', 'ROLE_SUPPORT'],
            'TODAY' => '2026-12-15',
            'LIMIT' => 500,
        ]);

        self::assertSame($holds, (new PhpRuleEvaluator())->holds(RuleJson::decode($rule), $record, RuleSchemas::tickets(), $variables));
    }

    /**
     * An API key acting as a role has no user: no rule about the user lets it through, not even
     * a negative one.
     */
    public function testAVariableWithoutAValueFailsWhateverTheOperator(): void
    {
        $evaluator = new PhpRuleEvaluator();
        $nobody = VariableValues::of([]);
        $record = ['owner' => self::LENA, 'title' => 'x'];

        foreach ([
            ['field' => 'owner', 'op' => 'eq', 'value' => ['var' => 'CURRENT_USER']],
            ['field' => 'owner', 'op' => 'neq', 'value' => ['var' => 'CURRENT_USER']],
            ['field' => 'title', 'op' => 'in', 'value' => ['var' => 'CURRENT_USER.roles']],
            ['var' => 'CURRENT_USER.roles', 'op' => 'not_contains', 'value' => 'ROLE_ADMIN'],
            ['var' => 'CURRENT_USER', 'op' => 'not_empty'],
        ] as $rule) {
            self::assertFalse($evaluator->holds(RuleJson::decode($rule), $record, RuleSchemas::tickets(), $nobody), json_encode($rule, \JSON_THROW_ON_ERROR));
        }
        self::assertTrue($evaluator->holds(RuleJson::decode(['var' => 'CURRENT_USER', 'op' => 'empty']), $record, RuleSchemas::tickets(), $nobody));
    }

    public function testAsksForAVariableOnce(): void
    {
        $asked = 0;
        $variables = new VariableValues(static function (string $name) use (&$asked): string {
            ++$asked;

            return self::LENA;
        });
        $rule = RuleJson::decode(['field' => 'owner', 'op' => 'eq', 'value' => ['var' => 'CURRENT_USER']]);
        $evaluator = new PhpRuleEvaluator();

        foreach (range(1, 3) as $i) {
            $evaluator->holds($rule, ['owner' => self::LENA], RuleSchemas::tickets(), $variables);
        }

        self::assertSame(1, $asked);
    }
}
