<?php

declare(strict_types=1);

namespace App\Module\Record\Contract;

use App\Module\Metadata\Contract\Exception\ObjectDefinitionNotFound;

/**
 * The records deleted, which stay in their tables.
 */
interface DeletedRecordsInterface
{
    /**
     * Empties the unique fields of a deleted record, the archived ones too: their values, reserved until
     * then (docs/field-types.md), can be used again. For records that are nobody's, written again
     * later: a package's samples. A live record, or none, is left as it is.
     *
     * @throws ObjectDefinitionNotFound
     */
    public function releaseUniqueValues(string $objectName, string $id): void;
}
