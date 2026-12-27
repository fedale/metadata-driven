<?php

declare(strict_types=1);

namespace App\Module\Record\Contract;

use App\Module\Metadata\Contract\Exception\ObjectDefinitionNotFound;
use App\Module\Record\Contract\Dto\RecordOutput;

/**
 * The live records as they are stored, whoever asks: no read policy, no field left out. For work
 * that decides on them and shows none of their values (whether deleting a record would touch
 * another): what the user may not read counts all the same. Whatever shows a record reads it
 * through RecordFinderInterface.
 */
interface WholeRecordsInterface
{
    /**
     * @throws ObjectDefinitionNotFound
     *
     * @phpstan-impure the result changes after every write
     */
    public function find(string $objectName, string $id): ?RecordOutput;

    /**
     * The records whose relation points at a record, or whose many-to-many field links to it; the
     * object and the field may be archived.
     *
     * @return list<string> their ids
     *
     * @throws ObjectDefinitionNotFound
     *
     * @phpstan-impure the result changes after every write
     */
    public function referencingIds(string $objectName, string $fieldName, string $targetId): array;
}
