<?php

declare(strict_types=1);

namespace App\Module\Record\Contract;

use App\Module\Record\Contract\Dto\RecordColumn;

/**
 * Columns other modules add to an object's record grids, read-only texts that are no field of
 * the record (the portal access of a portal object's records): the Record module asks for their
 * values once per page of rows, never per row. They are neither filtered nor sorted.
 * Implementations are tagged "app.record_columns" automatically.
 */
interface RecordColumnsInterface
{
    /**
     * The columns the current user sees on the object's grids.
     *
     * @return list<RecordColumn>
     */
    public function columnsFor(string $objectName): array;

    /**
     * The texts of a page of records, for the columns columnsFor() gave: a record or a column
     * missing is an empty cell.
     *
     * @param list<string> $recordIds
     *
     * @return array<string, array<string, string>> record id => column name => text
     */
    public function valuesFor(string $objectName, array $recordIds): array;
}
