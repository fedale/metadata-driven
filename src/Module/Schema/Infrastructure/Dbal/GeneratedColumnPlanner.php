<?php

declare(strict_types=1);

namespace App\Module\Schema\Infrastructure\Dbal;

use App\Module\FieldType\Contract\FormulaSqlInterface;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Shared\Workspace\CurrentWorkspace;
use Doctrine\DBAL\Connection;

/**
 * The generated columns of the formula fields (docs/internal/computed-fields-plan.md, decision
 * 1), planned on their own: DBAL describes no generated column, so they are kept out of its
 * comparison and written here, `GENERATED ALWAYS AS (…) STORED`.
 *
 * Each one carries its formula's signature in its comment (`formula:<sha-256>`, FormulaSqlInterface):
 * when the signature differs (the formula, its result, a formula it reads changed), the column is
 * dropped and added again, which PostgreSQL fills for every row: its values are derived, nothing is
 * lost. A rename leaves the signature as it is.
 */
final class GeneratedColumnPlanner
{
    private const string COMMENT_PREFIX = 'formula:';

    public function __construct(
        private readonly Connection $connection,
        private readonly FormulaSqlInterface $formulas,
        private readonly CurrentWorkspace $workspace,
    ) {
    }

    /**
     * The columns of the object's formulas, archived ones included (their column stays): the
     * DBAL comparison must not see them.
     *
     * @return list<string>
     */
    public function columns(ObjectDefinitionDto $object): array
    {
        $columns = [];
        foreach ([...$object->fields, ...$object->archivedFields] as $field) {
            if ($field->isComputed()) {
                $columns[] = $field->columnName;
            }
        }

        return $columns;
    }

    /**
     * The statements bringing the generated columns of the active formulas in line, after the
     * table's own (the columns they read exist by then).
     *
     * @param bool $tableExists false: the table is being created, it has none yet
     *
     * @return list<string>
     */
    public function statements(ObjectDefinitionDto $object, bool $tableExists): array
    {
        $existing = $tableExists ? $this->existing($object) : [];
        $table = $this->table($object);
        $statements = [];
        foreach ($object->fields as $field) {
            if (!$field->isComputed()) {
                continue;
            }
            $column = $this->connection->quoteSingleIdentifier($field->columnName);
            $generated = $this->formulas->generatedColumn($object, $field);
            $comment = self::COMMENT_PREFIX.$generated['signature'];
            if (\array_key_exists($field->columnName, $existing)) {
                if ($existing[$field->columnName] === $comment) {
                    continue;
                }
                $statements[] = \sprintf('ALTER TABLE %s DROP COLUMN %s', $table, $column);
            }
            $statements[] = \sprintf('ALTER TABLE %s ADD COLUMN %s %s GENERATED ALWAYS AS (%s) STORED', $table, $column, $generated['type'], $generated['expression']);
            $statements[] = \sprintf('COMMENT ON COLUMN %s.%s IS %s', $table, $column, $this->connection->quote($comment));
        }

        return $statements;
    }

    /**
     * The table's generated columns and their comments.
     *
     * @return array<string, string|null> column => comment
     */
    private function existing(ObjectDefinitionDto $object): array
    {
        /** @var array<string, string|null> $columns */
        $columns = $this->connection->fetchAllKeyValue(
            "SELECT a.attname, col_description(a.attrelid, a.attnum) FROM pg_attribute a WHERE a.attrelid = to_regclass(?) AND a.attnum > 0 AND NOT a.attisdropped AND a.attgenerated = 's'",
            [$this->table($object)],
        );

        return $columns;
    }

    private function table(ObjectDefinitionDto $object): string
    {
        return $this->connection->quoteSingleIdentifier($this->workspace->dataSchema()).'.'.$this->connection->quoteSingleIdentifier($object->tableName);
    }
}
