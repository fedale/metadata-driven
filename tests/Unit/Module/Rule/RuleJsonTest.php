<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Rule;

use App\Module\Rule\Contract\Comparison;
use App\Module\Rule\Contract\Connector;
use App\Module\Rule\Contract\Group;
use App\Module\Rule\Contract\InvalidRule;
use App\Module\Rule\Contract\Operator;
use App\Module\Rule\Contract\Reference;
use App\Module\Rule\Contract\RuleJson;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RuleJsonTest extends TestCase
{
    public function testReadsGroupsComparisonsAndVariables(): void
    {
        $rule = RuleJson::decode(['any' => [
            ['var' => 'CURRENT_USER.roles', 'op' => 'contains', 'value' => 'ROLE_MANAGER'],
            ['all' => [
                ['field' => 'status', 'op' => 'in', 'value' => ['open', 'review']],
                ['field' => 'owner', 'op' => 'eq', 'value' => ['var' => 'CURRENT_USER']],
                ['field' => 'closed_at', 'op' => 'empty'],
            ]],
        ]]);

        self::assertInstanceOf(Group::class, $rule);
        self::assertSame(Connector::Any, $rule->connector);
        $roles = $rule->rules[0];
        self::assertInstanceOf(Comparison::class, $roles);
        self::assertTrue($roles->subject->variable);
        self::assertSame('CURRENT_USER.roles', $roles->subject->name);
        $nested = $rule->rules[1];
        self::assertInstanceOf(Group::class, $nested);
        $owner = $nested->rules[1];
        self::assertInstanceOf(Comparison::class, $owner);
        self::assertEquals(Reference::variable('CURRENT_USER'), $owner->value);
        $empty = $nested->rules[2];
        self::assertInstanceOf(Comparison::class, $empty);
        self::assertSame(Operator::Empty, $empty->operator);
    }

    public function testWritesBackWhatItRead(): void
    {
        $json = '{"any":[{"var":"CURRENT_USER.roles","op":"contains","value":"ROLE_MANAGER"},{"all":[{"field":"amount","op":"between","value":[10,20]},{"field":"owner","op":"eq","value":{"var":"CURRENT_USER"}},{"field":"note","op":"not_empty"}]}]}';

        self::assertSame($json, RuleJson::encodeString(RuleJson::decodeString($json)));
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function malformed(): iterable
    {
        yield 'a list' => [[['field' => 'a', 'op' => 'eq', 'value' => 1]], ''];
        yield 'a group with something else' => [['all' => [], 'field' => 'a'], ''];
        yield 'a group of no list' => [['any' => 'x'], ''];
        yield 'field and var' => [['field' => 'a', 'var' => 'NOW', 'op' => 'empty'], ''];
        yield 'neither' => [['op' => 'empty'], ''];
        yield 'no operator' => [['field' => 'a'], ''];
        yield 'a key of its own' => [['field' => 'a', 'op' => 'eq', 'value' => 1, 'note' => 'x'], ''];
        yield 'a value of no variable' => [['field' => 'a', 'op' => 'eq', 'value' => ['name' => 'x']], ''];
        yield 'deeper' => [['all' => [['field' => 'a', 'op' => 'empty'], ['any' => [7]]]], '1.0'];
    }

    #[DataProvider('malformed')]
    public function testRefusesAMalformedShapeWhereItIs(mixed $data, string $path): void
    {
        try {
            RuleJson::decode($data);
            self::fail('Read.');
        } catch (InvalidRule $e) {
            self::assertSame($path, $e->problems[0]->path);
            self::assertSame('rule.malformed', $e->problems[0]->message->key);
        }
    }

    public function testNamesAnUnknownOperator(): void
    {
        $this->expectException(InvalidRule::class);
        $this->expectExceptionMessage('There is no operator "like".');

        RuleJson::decode(['field' => 'a', 'op' => 'like', 'value' => 'x']);
    }

    public function testRefusesInvalidJson(): void
    {
        $this->expectException(InvalidRule::class);
        $this->expectExceptionMessage('The rule is no valid JSON.');

        RuleJson::decodeString('{"all": [');
    }
}
