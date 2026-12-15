<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract\Dto;

/**
 * The columns every record table gets besides its fields' (TableDefinitionFactory builds them):
 * no field may take their names. Unlike the system fields (SystemField) they are no fields: the
 * application reads and writes them itself.
 */
enum SystemColumn: string
{
    case Id = 'id';
    case CreatedAt = 'created_at';
    case UpdatedAt = 'updated_at';
    case CreatedBy = 'created_by';
    // Records are soft deleted: a record in the bin has it set.
    case DeletedAt = 'deleted_at';
    // Manual order of the records, any integer: negatives go before the default, 0.
    case Sort = 'sort';

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_map(static fn (self $column): string => $column->value, self::cases());
    }
}
