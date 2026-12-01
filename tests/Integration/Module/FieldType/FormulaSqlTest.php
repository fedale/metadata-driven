<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\FieldType;

use App\Module\FieldType\Domain\Formula\FormulaColumn;
use App\Module\FieldType\Domain\Formula\FormulaType;
use App\Module\FieldType\Domain\Formula\Parser;
use App\Module\FieldType\Domain\Formula\SqlCompiler;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Every formula compiles to an expression PostgreSQL takes in a generated column (immutable
 * functions only), and computes what it says, on a row of a table of every type.
 */
final class FormulaSqlTest extends KernelTestCase
{
    private const array COLUMNS = [
        'price' => ['numeric(10,2)', FormulaType::Number, '12.50'],
        'quantity' => ['integer', FormulaType::Number, '4'],
        'zero' => ['integer', FormulaType::Number, '0'],
        'first_name' => ['varchar(50)', FormulaType::Text, "'Ada'"],
        'last_name' => ['varchar(50)', FormulaType::Text, "'Lovelace'"],
        'nickname' => ['varchar(50)', FormulaType::Text, "''"],
        'paid' => ['boolean', FormulaType::Boolean, 'TRUE'],
        'starts_on' => ['date', FormulaType::Date, "'2024-03-12'"],
        'ends_on' => ['date', FormulaType::Date, "'2024-04-01'"],
        'due_on' => ['date', FormulaType::Date, 'NULL'],
        // 23:30 UTC on the 12th: still the 12th in UTC, whatever the session's zone.
        'sent_at' => ['timestamptz', FormulaType::Date, "'2024-03-12 23:30:00+00'"],
    ];

    /**
     * @return iterable<string, array{string, string, string|null}>
     */
    public static function formulas(): iterable
    {
        yield 'arithmetic' => ['{price} * {quantity}', 'numeric', '50.00'];
        yield 'precedence' => ['1 + 2 * 3 - -1', 'numeric', '8'];
        yield 'round' => ['round({price} / 3, 2)', 'numeric', '4.17'];
        yield 'division by zero' => ['{price} / {zero}', 'numeric', null];
        yield 'modulo by zero' => ['{quantity} % {zero}', 'numeric', null];
        yield 'modulo' => ['{quantity} % 3', 'numeric', '1'];
        yield 'floor ceil abs' => ['floor({price}) + ceil({price}) + abs(-2)', 'numeric', '27'];
        yield 'least ignores null' => ['min({starts_on}, {due_on}, {ends_on})', 'date', '2024-03-12'];
        yield 'joined texts' => ['{first_name} & " " & upper({last_name})', 'text', 'Ada LOVELACE'];
        yield 'joined with null' => ['{first_name} & if({paid}, null, "!")', 'text', 'Ada'];
        yield 'a quote in a text' => ['"it\'s ""ok"""', 'text', 'it\'s "ok"'];
        yield 'left right length trim lower' => ['left({last_name}, 4) & right(lower({last_name}), 2) & text(length(trim("  ab ")))', 'text', 'Lovece2'];
        yield 'if on an empty text' => ['if({nickname}, {nickname}, {first_name})', 'text', 'Ada'];
        yield 'if on a null date' => ['if({due_on}, "due", "open")', 'text', 'open'];
        yield 'is empty' => ['is_empty({nickname}) and is_empty({due_on}) and not is_empty({paid})', 'boolean', 'true'];
        yield 'comparison' => ['{price} >= 12.5 and {first_name} <> "Bob" and {paid} = true', 'boolean', 'true'];
        yield 'dates' => ['add_days({starts_on}, 30)', 'date', '2024-04-11'];
        yield 'days between' => ['days_between({starts_on}, {ends_on})', 'numeric', '20'];
        yield 'parts of a date' => ['year({ends_on}) * 10000 + month({ends_on}) * 100 + day({ends_on})', 'numeric', '20240401'];
        yield 'a moment in UTC' => ['day({sent_at})', 'numeric', '12'];
        yield 'a date as text' => ['text({starts_on}) & " " & text({paid}) & " " & text({quantity})', 'text', '2024-03-12 true 4'];
        yield 'coalesce' => ['coalesce({due_on}, {starts_on})', 'date', '2024-03-12'];
    }

    #[DataProvider('formulas')]
    public function testPostgresqlTakesItInAGeneratedColumnAndComputesIt(string $formula, string $columnType, ?string $expected): void
    {
        $connection = self::getContainer()->get(Connection::class);
        // A zone far from UTC: a moment must not follow the session's.
        $connection->executeStatement("SET LOCAL TIME ZONE 'Pacific/Kiritimati'");
        $definitions = [];
        $columns = [];
        foreach (self::COLUMNS as $name => [$type, $formulaType]) {
            $definitions[] = \sprintf('"%s" %s', $name, $type);
            $columns[$name] = new FormulaColumn('"'.$name.'"', $formulaType, 'timestamptz' === $type);
        }
        $connection->executeStatement(\sprintf('CREATE TEMP TABLE formula_test (%s) ON COMMIT DROP', implode(', ', $definitions)));

        $sql = (new SqlCompiler($columns, $formula))->compile((new Parser())->parse($formula));
        $connection->executeStatement(\sprintf('ALTER TABLE formula_test ADD COLUMN result %s GENERATED ALWAYS AS (%s) STORED', $columnType, $sql));
        $connection->executeStatement(\sprintf(
            'INSERT INTO formula_test (%s) VALUES (%s)',
            implode(', ', array_map(static fn (string $name): string => '"'.$name.'"', array_keys(self::COLUMNS))),
            implode(', ', array_column(self::COLUMNS, 2)),
        ));

        $value = $connection->fetchOne('SELECT result FROM formula_test');
        self::assertSame($expected, match (true) {
            null === $value => null,
            \is_bool($value) => $value ? 'true' : 'false',
            \is_scalar($value) => (string) $value,
            default => get_debug_type($value),
        });
        $connection->executeStatement('DROP TABLE formula_test');
    }
}
