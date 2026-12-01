<?php

declare(strict_types=1);

namespace App\Module\FieldType\Infrastructure\Formula;

use App\Module\FieldType\Application\Formula\FormulaFields;
use App\Module\FieldType\Contract\FormulaPreviewInterface;
use App\Module\FieldType\Domain\Type\FormulaFieldType;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Shared\Message\Message;
use App\Shared\Workspace\CurrentWorkspace;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;

/**
 * The formula checked against its object, then computed for the first records (the oldest, not
 * deleted): the same SQL as its generated column would be, read, nothing written.
 */
final class DbalFormulaPreview implements FormulaPreviewInterface
{
    public function __construct(
        private readonly FormulaFields $formulas,
        private readonly Connection $connection,
        private readonly CurrentWorkspace $workspace,
    ) {
    }

    public function preview(ObjectDefinitionDto $object, string $fieldName, array $settings): array
    {
        $settings += (new FormulaFieldType())->defaultSettings();
        $fields = [];
        foreach ($object->fields as $name => $field) {
            if ($name !== $fieldName) {
                $fields[$name] = ['type' => $field->type, 'settings' => $field->settings];
            }
        }
        $errors = $this->formulas->errors($fieldName, $settings, $fields);
        if ([] !== $errors) {
            return ['errors' => $errors, 'values' => []];
        }
        $field = new FieldDefinitionDto('', $fieldName, $fieldName, FormulaFieldType::NAME, $fieldName, false, false, $settings, 0, false);
        $generated = $this->formulas->generatedColumn($object, $field);
        $table = $this->connection->quoteSingleIdentifier($this->workspace->dataSchema()).'.'.$this->connection->quoteSingleIdentifier($object->tableName);
        // In a transaction of its own (a savepoint inside the caller's): a failed query would
        // otherwise leave the caller's transaction aborted.
        $this->connection->beginTransaction();
        try {
            /** @var list<mixed> $values */
            $values = $this->connection->fetchFirstColumn(\sprintf(
                'SELECT %s FROM %s WHERE deleted_at IS NULL ORDER BY created_at, id LIMIT %d',
                $generated['expression'],
                $table,
                self::RECORDS,
            ));
            $this->connection->commit();
        } catch (DbalException) {
            $this->connection->rollBack();

            // A value out of its column's range (a number too large for its digits).
            return ['errors' => [new Message('field_type.formula.not_computable', 'PostgreSQL cannot compute it for these records: a value out of range?')], 'values' => []];
        }

        return ['errors' => [], 'values' => array_map(static fn (mixed $value): ?string => match (true) {
            null === $value => null,
            \is_bool($value) => $value ? 'true' : 'false',
            \is_scalar($value) => (string) $value,
            default => null,
        }, $values)];
    }
}
