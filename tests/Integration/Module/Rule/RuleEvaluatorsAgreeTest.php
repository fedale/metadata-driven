<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\Rule;

use App\Module\Rule\Application\PhpRuleEvaluator;
use App\Module\Rule\Application\RuleValidator;
use App\Module\Rule\Application\SqlRuleCompiler;
use App\Module\Rule\Contract\ColumnResolverInterface;
use App\Module\Rule\Contract\RuleJson;
use App\Module\Rule\Contract\UnsupportedRule;
use App\Module\Rule\Contract\VariableValues;
use App\Tests\Unit\Module\Rule\RuleSchemas;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The promise of the rule engine: the SQL selects exactly the rows the PHP evaluator lets
 * through. Every rule runs both ways on rows read back from PostgreSQL, missing values,
 * empty texts, case and LIKE's wildcards included.
 */
final class RuleEvaluatorsAgreeTest extends KernelTestCase
{
    private const string LENA = '0193f4a2-7c1e-7d3a-9b2f-1a2b3c4d5e6f';
    private const string BRUNO = '0193f4a2-7c1e-7d3a-9b2f-ffffffffffff';

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->executeStatement('CREATE TEMPORARY TABLE rule_ticket (id INT PRIMARY KEY, title TEXT, status TEXT, owner UUID, amount NUMERIC(12, 2), urgent BOOLEAN, due DATE, opened_at TIMESTAMPTZ, slot TIME)');
        $rows = [
            [1, 'Printer jammed', 'open', self::LENA, '120.50', false, '2026-12-20', '2026-12-15 09:30:00+01', '09:00'],
            [2, 'printer JAMMED again', 'review', self::BRUNO, '99.99', true, '2026-12-15', '2026-12-15 08:30:00+00', '12:30'],
            [3, '100% done_now', 'closed', self::LENA, '500', null, '2026-11-30', '2026-12-01 00:00:00+00', '18:00:15'],
            [4, '', 'open', null, '0', false, null, null, null],
            [5, null, null, null, null, null, null, null, null],
            [6, 'Scanner', 'Open', self::BRUNO, '-3.5', true, '2027-01-01', '2026-12-31 23:59:59+00', '00:00'],
        ];
        foreach ($rows as $row) {
            $this->connection->executeStatement('INSERT INTO rule_ticket VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', $row, [1 => 'string', 5 => 'boolean']);
        }
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DROP TABLE IF EXISTS rule_ticket');
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function rules(): iterable
    {
        foreach ([
            'text eq' => ['field' => 'title', 'op' => 'eq', 'value' => 'Printer jammed'],
            'text eq empty' => ['field' => 'title', 'op' => 'eq', 'value' => ''],
            'text neq' => ['field' => 'title', 'op' => 'neq', 'value' => 'Printer jammed'],
            'contains' => ['field' => 'title', 'op' => 'contains', 'value' => 'jammed'],
            'contains a wildcard' => ['field' => 'title', 'op' => 'contains', 'value' => '%'],
            'contains an underscore' => ['field' => 'title', 'op' => 'contains', 'value' => 'e_n'],
            'not contains' => ['field' => 'title', 'op' => 'not_contains', 'value' => 'printer'],
            'starts with' => ['field' => 'title', 'op' => 'starts_with', 'value' => 'PRINTER'],
            'ends with' => ['field' => 'title', 'op' => 'ends_with', 'value' => '_now'],
            'text in' => ['field' => 'title', 'op' => 'in', 'value' => ['Scanner', '']],
            'text empty' => ['field' => 'title', 'op' => 'empty'],
            'text not empty' => ['field' => 'title', 'op' => 'not_empty'],
            'choice eq is exact' => ['field' => 'status', 'op' => 'eq', 'value' => 'open'],
            'choice in' => ['field' => 'status', 'op' => 'in', 'value' => ['open', 'review']],
            'choice neq' => ['field' => 'status', 'op' => 'neq', 'value' => 'closed'],
            'id and the user' => ['field' => 'owner', 'op' => 'eq', 'value' => ['var' => 'CURRENT_USER']],
            'id, upper case' => ['field' => 'owner', 'op' => 'eq', 'value' => strtoupper(self::BRUNO)],
            'id neq the user' => ['field' => 'owner', 'op' => 'neq', 'value' => ['var' => 'CURRENT_USER']],
            'id empty' => ['field' => 'owner', 'op' => 'empty'],
            'number eq' => ['field' => 'amount', 'op' => 'eq', 'value' => '120.5'],
            'number lt' => ['field' => 'amount', 'op' => 'lt', 'value' => 100],
            'number gte a variable' => ['field' => 'amount', 'op' => 'gte', 'value' => ['var' => 'LIMIT']],
            'number between' => ['field' => 'amount', 'op' => 'between', 'value' => [-5, 120.5]],
            'number in' => ['field' => 'amount', 'op' => 'in', 'value' => [0, 500, 7]],
            'boolean true' => ['field' => 'urgent', 'op' => 'eq', 'value' => true],
            'boolean neq true' => ['field' => 'urgent', 'op' => 'neq', 'value' => true],
            'boolean empty' => ['field' => 'urgent', 'op' => 'empty'],
            'date lt today' => ['field' => 'due', 'op' => 'lt', 'value' => ['var' => 'TODAY']],
            'date eq today' => ['field' => 'due', 'op' => 'eq', 'value' => ['var' => 'TODAY']],
            'date between' => ['field' => 'due', 'op' => 'between', 'value' => ['2026-12-01', '2026-12-31']],
            'moment across zones' => ['field' => 'opened_at', 'op' => 'eq', 'value' => '2026-12-15T08:30:00Z'],
            'moment before now' => ['field' => 'opened_at', 'op' => 'lt', 'value' => ['var' => 'NOW']],
            'time gt' => ['field' => 'slot', 'op' => 'gt', 'value' => '09:00'],
            'time not empty' => ['field' => 'slot', 'op' => 'not_empty'],
            'a role the user holds' => ['var' => 'CURRENT_USER.roles', 'op' => 'contains', 'value' => 'ROLE_SALES'],
            'a role the user lacks' => ['var' => 'CURRENT_USER.roles', 'op' => 'contains', 'value' => 'ROLE_ADMIN'],
            'in the user\'s roles' => ['field' => 'status', 'op' => 'in', 'value' => ['var' => 'CURRENT_USER.roles']],
            'or, nested' => ['any' => [
                ['var' => 'CURRENT_USER.roles', 'op' => 'contains', 'value' => 'ROLE_ADMIN'],
                ['all' => [['field' => 'owner', 'op' => 'eq', 'value' => ['var' => 'CURRENT_USER']], ['field' => 'status', 'op' => 'neq', 'value' => 'closed']]],
                ['field' => 'urgent', 'op' => 'eq', 'value' => true],
            ]],
            'all of nothing' => ['all' => []],
            'any of nothing' => ['any' => []],
        ] as $name => $rule) {
            yield $name => [$rule];
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('rules')]
    public function testTheSqlSelectsWhatThePhpLetsThrough(array $data): void
    {
        $schema = RuleSchemas::tickets();
        $rule = RuleJson::decode($data);
        (new RuleValidator())->assertValid($rule, $schema);
        $evaluator = new PhpRuleEvaluator();

        foreach ([$this->lena(), VariableValues::of([])] as $variables) {
            $condition = self::compiler()->compile($rule, $schema, self::columns(), $variables, 'p');
            $bySql = array_map(self::id(...), $this->connection->fetchFirstColumn(
                'SELECT t.id FROM rule_ticket t WHERE '.$condition->sql.' ORDER BY t.id',
                $condition->parameters,
                $condition->types,
            ));
            $byPhp = [];
            foreach ($this->connection->fetchAllAssociative('SELECT * FROM rule_ticket ORDER BY id') as $row) {
                if ($evaluator->holds($rule, $row, $schema, $variables)) {
                    $byPhp[] = self::id($row['id']);
                }
            }

            self::assertSame($byPhp, $bySql, $condition->sql);
        }
    }

    /**
     * Agreeing is not enough: both could be wrong alike. A few rules with the rows they select.
     */
    public function testSelectsTheRowsItShould(): void
    {
        foreach ([
            [['field' => 'title', 'op' => 'contains', 'value' => '%'], [3]],
            [['field' => 'title', 'op' => 'not_contains', 'value' => 'printer'], [3, 4, 5, 6]],
            [['field' => 'status', 'op' => 'eq', 'value' => 'open'], [1, 4]],
            [['field' => 'owner', 'op' => 'eq', 'value' => ['var' => 'CURRENT_USER']], [1, 3]],
            [['field' => 'amount', 'op' => 'between', 'value' => [-5, 120.5]], [1, 2, 4, 6]],
            [['field' => 'urgent', 'op' => 'neq', 'value' => true], [1, 3, 4, 5]],
            [['field' => 'opened_at', 'op' => 'eq', 'value' => '2026-12-15T08:30:00Z'], [1, 2]],
            [['field' => 'title', 'op' => 'empty'], [4, 5]],
        ] as [$data, $ids]) {
            $condition = self::compiler()->compile(RuleJson::decode($data), RuleSchemas::tickets(), self::columns(), $this->lena(), 'p');
            $selected = array_map(self::id(...), $this->connection->fetchFirstColumn('SELECT t.id FROM rule_ticket t WHERE '.$condition->sql.' ORDER BY t.id', $condition->parameters, $condition->types));

            self::assertSame($ids, $selected, $condition->sql);
        }
    }

    public function testAComparisonOnTheContextNeverReachesTheQuery(): void
    {
        $rule = RuleJson::decode(['all' => [
            ['var' => 'CURRENT_USER.roles', 'op' => 'contains', 'value' => 'ROLE_SALES'],
            ['field' => 'owner', 'op' => 'eq', 'value' => ['var' => 'CURRENT_USER']],
        ]]);

        $condition = self::compiler()->compile($rule, RuleSchemas::tickets(), self::columns(), $this->lena(), 'p');

        self::assertSame('(TRUE AND COALESCE(CAST("t"."owner" AS TEXT) = :p_0, FALSE))', $condition->sql);
        self::assertSame(['p_0' => self::LENA], $condition->parameters);
    }

    public function testAListFieldHasNoSql(): void
    {
        $this->expectException(UnsupportedRule::class);

        self::compiler()->compile(RuleJson::decode(['field' => 'tags', 'op' => 'contains', 'value' => 'vip']), RuleSchemas::tickets(), self::columns(), $this->lena());
    }

    private static function id(mixed $id): int
    {
        return is_numeric($id) ? (int) $id : throw new \UnexpectedValueException('No id.');
    }

    private static function compiler(): SqlRuleCompiler
    {
        return new SqlRuleCompiler(new PhpRuleEvaluator());
    }

    private function lena(): VariableValues
    {
        return VariableValues::of([
            'CURRENT_USER' => self::LENA,
            'CURRENT_USER.roles' => ['ROLE_SALES', 'open'],
            'TODAY' => '2026-12-15',
            'NOW' => new \DateTimeImmutable('2026-12-15T12:00:00Z'),
            'LIMIT' => '120.50',
        ]);
    }

    private static function columns(): ColumnResolverInterface
    {
        return new class implements ColumnResolverInterface {
            public function column(string $field): string
            {
                return '"t"."'.$field.'"';
            }
        };
    }
}
