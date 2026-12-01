<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\FieldType\Formula;

use App\Module\FieldType\Domain\Formula\FormulaColumn;
use App\Module\FieldType\Domain\Formula\FormulaError;
use App\Module\FieldType\Domain\Formula\FormulaType;
use App\Module\FieldType\Domain\Formula\Node\Binary;
use App\Module\FieldType\Domain\Formula\Node\Call;
use App\Module\FieldType\Domain\Formula\Node\Literal;
use App\Module\FieldType\Domain\Formula\Parser;
use App\Module\FieldType\Domain\Formula\SqlCompiler;
use App\Module\FieldType\Domain\Formula\TypeChecker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The formula language: read into a tree, type-checked, compiled to SQL; its errors, and where
 * they are.
 */
final class FormulaTest extends TestCase
{
    private const array FIELDS = [
        'price' => FormulaType::Number,
        'quantity' => FormulaType::Number,
        'first_name' => FormulaType::Text,
        'last_name' => FormulaType::Text,
        'paid' => FormulaType::Boolean,
        'starts_on' => FormulaType::Date,
        'ends_on' => FormulaType::Date,
    ];

    public function testReadsThePrecedenceOfTheOperators(): void
    {
        $node = (new Parser())->parse('1 + 2 * 3 > 6 and not {paid} or {price} = 1');

        self::assertInstanceOf(Binary::class, $node);
        self::assertSame('or', $node->operator);
        self::assertInstanceOf(Binary::class, $node->left);
        self::assertSame('and', $node->left->operator);
        $comparison = $node->left->left;
        self::assertInstanceOf(Binary::class, $comparison);
        self::assertSame('>', $comparison->operator);
        self::assertInstanceOf(Binary::class, $comparison->left);
        self::assertSame('+', $comparison->left->operator);
        self::assertInstanceOf(Binary::class, $comparison->left->right);
        self::assertSame('*', $comparison->left->right->operator);
    }

    public function testReadsTextsFieldsCallsAndWordsInAnyCase(): void
    {
        $node = (new Parser())->parse('IF( { paid } , "say ""hi""", Null )');

        self::assertInstanceOf(Call::class, $node);
        self::assertSame('if', $node->name);
        self::assertCount(3, $node->arguments);
        self::assertInstanceOf(Literal::class, $node->arguments[1]);
        self::assertSame('say "hi"', $node->arguments[1]->value);
        self::assertSame(FormulaType::Null, $node->arguments[2] instanceof Literal ? $node->arguments[2]->type : null);
        self::assertSame(['paid'], TypeChecker::fieldsOf($node));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function syntaxErrors(): iterable
    {
        yield 'empty' => ['  ', 'The formula is empty.'];
        yield 'operator at the end' => ['{price} *', 'The formula ends too soon at 1:10.'];
        yield 'unclosed parenthesis' => ["round({price}\n", 'The formula ends too soon at 2:1.'];
        yield 'unclosed text' => ['"open', 'A text is not closed at 1:1.'];
        yield 'field in capitals' => ['{Price}', 'A field is written {name}, in lower case, at 1:1.'];
        yield 'unknown character' => ['{price} ^ 2', 'Unknown character "^" at 1:9.'];
        yield 'two values' => ['{price} {quantity}', 'Unexpected {quantity} at 1:9.'];
        yield 'a bare word' => ['price', 'Unexpected price at 1:1.'];
        yield 'chained comparison' => ['1 < {price} < 3', 'Compare two values at a time at 1:13: join the comparisons with "and".'];
        yield 'nested too deep' => [str_repeat('(', 40).'1'.str_repeat(')', 40), 'The formula nests too deep at 1:33.'];
    }

    #[DataProvider('syntaxErrors')]
    public function testSaysWhereTheFormulaCannotBeRead(string $formula, string $message): void
    {
        try {
            (new Parser())->parse($formula);
            self::fail('Read: '.$formula);
        } catch (FormulaError $e) {
            self::assertSame($message, $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string, FormulaType}>
     */
    public static function types(): iterable
    {
        yield 'arithmetic' => ['round({price} * {quantity} / 3, 2)', FormulaType::Number];
        yield 'joined texts' => ['{first_name} & " " & upper({last_name})', FormulaType::Text];
        yield 'condition' => ['{price} >= 10 and not {paid}', FormulaType::Boolean];
        yield 'if on a value' => ['if({starts_on}, "planned", "open")', FormulaType::Text];
        yield 'if with null' => ['if({paid}, null, {price})', FormulaType::Number];
        yield 'dates' => ['add_days(max({starts_on}, {ends_on}), 7)', FormulaType::Date];
        yield 'days' => ['days_between({starts_on}, {ends_on}) + year({ends_on})', FormulaType::Number];
        yield 'as text' => ['"From " & text({starts_on}) & ", " & text({price})', FormulaType::Text];
        yield 'is empty' => ['is_empty({last_name}) or {first_name} <> "Ada"', FormulaType::Boolean];
        yield 'coalesce' => ['coalesce({price}, {quantity}, 0)', FormulaType::Number];
    }

    #[DataProvider('types')]
    public function testTypesAFormula(string $formula, FormulaType $type): void
    {
        self::assertSame($type, (new TypeChecker(self::FIELDS, $formula))->type((new Parser())->parse($formula)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function typeErrors(): iterable
    {
        yield 'unknown field' => ['{prise} * 2', 'Unknown field "prise" at 1:1.'];
        yield 'text joined to a number' => ['{first_name} & {price}', '"&" needs a text, not a number, at 1:16.'];
        yield 'number plus text' => ['{price} + "1"', '"+" needs a number, not a text, at 1:11.'];
        yield 'unknown function' => ['today()', 'Unknown function "today" at 1:1.'];
        yield 'arguments' => ['round()', 'round() takes 1 to 2 values at 1:1.'];
        yield 'exactly' => ['days_between({starts_on})', 'days_between() takes 2 value(s) at 1:1.'];
        yield 'at least' => ['coalesce()', 'coalesce() takes at least 1 value(s) at 1:1.'];
        yield 'argument type' => ['year({price})', 'year() needs a date, not a number, at 1:6.'];
        yield 'if branches' => ['if({paid}, 1, "one")', 'These values are of two types, a number and a text, at 1:15.'];
        yield 'compare types' => ['{price} = {first_name}', 'These values are of two types, a number and a text, at 1:9.'];
        yield 'compare null' => ['{price} = null', 'Compare with null through is_empty() at 1:9.'];
        yield 'order of booleans' => ['{paid} < true', '"<" needs a number, a text or a date, not true or false, at 1:1.'];
        yield 'and' => ['{price} and {paid}', '"and" needs true or false, not a number, at 1:1.'];
    }

    #[DataProvider('typeErrors')]
    public function testSaysWhereTheTypesDoNotFit(string $formula, string $message): void
    {
        try {
            (new TypeChecker(self::FIELDS, $formula))->type((new Parser())->parse($formula));
            self::fail('Typed: '.$formula);
        } catch (FormulaError $e) {
            self::assertSame($message, $e->getMessage());
        }
    }

    public function testNestedConditionsCompileInLinearTime(): void
    {
        // Each level's condition is the next level: compiled twice per level, this was 2^31.
        $formula = str_repeat('if(', 31).'{price}'.str_repeat(', 1, 2)', 31);
        $columns = ['price' => new FormulaColumn('"price"', FormulaType::Number)];

        $started = hrtime(true);
        $sql = (new SqlCompiler($columns, $formula))->compile((new Parser())->parse($formula));

        self::assertLessThan(1_000_000_000, hrtime(true) - $started, 'under a second');
        self::assertLessThan(10_000, \strlen($sql));
        self::assertSame(1, substr_count($sql, '"price"'));
    }

    public function testCompilesToSqlWithEveryValueWrittenByTheCompiler(): void
    {
        $columns = [
            'price' => new FormulaColumn('"price"', FormulaType::Number),
            'name' => new FormulaColumn('"name"', FormulaType::Text),
            'at' => new FormulaColumn('"at"', FormulaType::Date, moment: true),
        ];
        $compile = static fn (string $formula): string => (new SqlCompiler($columns, $formula))->compile((new Parser())->parse($formula));

        self::assertSame('(CAST("price" AS numeric) / NULLIF(CAST(2 AS numeric), 0))', $compile('{price} / 2'));
        self::assertSame("(COALESCE(\"name\", '') || COALESCE('it''s', ''))", $compile('{name} & "it\'s"'));
        self::assertSame("(CASE WHEN (NULLIF(\"name\", '') IS NOT NULL) THEN TRUE ELSE FALSE END)", $compile('if({name}, true, false)'));
        self::assertSame("EXTRACT(YEAR FROM ((\"at\" AT TIME ZONE 'UTC')::date))", $compile('year({at})'));
        // A text cannot close its literal: the quote is doubled, the backslash stays a backslash.
        self::assertSame("'x'' OR 1=1 --\\'", $compile('"x\' OR 1=1 --\\"'));
    }
}
