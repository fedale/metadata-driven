<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Rule;

use App\Module\Rule\Contract\Reference;
use App\Module\Rule\Contract\RuleJson;
use App\Module\Rule\Contract\RuleVariableNames;
use PHPUnit\Framework\TestCase;

final class RuleVariableNamesTest extends TestCase
{
    public function testRenamesTheVariableAsSubjectAndAsValue(): void
    {
        $rule = RuleJson::decodeString('{"all":[{"field":"customer","op":"eq","value":{"var":"MY_RECORD.customer"}},{"var":"MY_RECORD.customer","op":"not_empty"},{"any":[{"field":"owner","op":"eq","value":{"var":"CURRENT_USER"}},{"field":"code","op":"in","value":["MY_RECORD.customer"]}]}]}');

        self::assertSame(
            '{"all":[{"field":"customer","op":"eq","value":{"var":"MY_RECORD.client"}},{"var":"MY_RECORD.client","op":"not_empty"},{"any":[{"field":"owner","op":"eq","value":{"var":"CURRENT_USER"}},{"field":"code","op":"in","value":["MY_RECORD.customer"]}]}]}',
            RuleJson::encodeString(RuleVariableNames::rename($rule, 'MY_RECORD.customer', 'MY_RECORD.client')),
            'Another variable and a literal of the same text stay.',
        );
    }

    public function testLeavesAFieldOfTheSameNameAlone(): void
    {
        $rule = RuleJson::decodeString('{"field": "MY_RECORD.customer", "op": "eq", "value": "x"}');

        self::assertSame(RuleJson::encode($rule), RuleJson::encode(RuleVariableNames::rename($rule, 'MY_RECORD.customer', 'MY_RECORD.client')));
    }

    public function testRenamesAPresetsReference(): void
    {
        $renamed = RuleVariableNames::value(Reference::variable('MY_RECORD.customer'), 'MY_RECORD.customer', 'MY_RECORD.client');

        self::assertEquals(Reference::variable('MY_RECORD.client'), $renamed);
        self::assertSame('literal', RuleVariableNames::value('literal', 'MY_RECORD.customer', 'MY_RECORD.client'));
    }
}
