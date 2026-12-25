<?php

declare(strict_types=1);

namespace App\Module\Schema\Contract;

use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Exception\ObjectDefinitionNotFound;
use App\Module\Schema\Contract\Dto\SchemaPlan;

/**
 * Keeps the physical record tables in line with the metadata.
 *
 * Destructive changes (dropping columns or indexes, altering existing columns) are
 * only planned when explicitly allowed; otherwise they are reported as skipped.
 */
interface SchemaSynchronizerInterface
{
    /**
     * Computes the DDL without executing it (dry run).
     *
     * @throws ObjectDefinitionNotFound
     */
    public function plan(string $objectName, bool $allowDestructive = false): SchemaPlan;

    /**
     * Computes and executes the DDL in a transaction, and logs what was applied.
     *
     * @throws ObjectDefinitionNotFound
     */
    public function synchronize(string $objectName, bool $allowDestructive = false): SchemaPlan;

    /**
     * Renames what a renamed object or field renames: the table, the columns, and the indexes
     * and constraints named after them, so that the table matches the new definition. The
     * records stay where they are.
     *
     * @param ObjectDefinitionDto $before the object as it was (its fields and archived fields)
     * @param ObjectDefinitionDto $after  the object as it is now, fields paired by id
     */
    public function rename(ObjectDefinitionDto $before, ObjectDefinitionDto $after): SchemaPlan;

    /**
     * Follows a field made unique, or no longer: drops the indexes the object no longer defines
     * among those it defined before, then synchronizes, which builds the new ones. Only those: an
     * index someone added to the table by hand stays (synchronize() reports it).
     *
     * @param ObjectDefinitionDto $before the object as it was
     * @param ObjectDefinitionDto $after  the object as it is now, under the same name
     */
    public function reindex(ObjectDefinitionDto $before, ObjectDefinitionDto $after): SchemaPlan;

    /**
     * Drops the table of a purged object, its records with it.
     *
     * @param list<ObjectDefinitionDto> $with the objects purged in the same go: their foreign keys to
     *                                        the table go first
     */
    public function dropTable(ObjectDefinitionDto $object, array $with = []): SchemaPlan;

    /**
     * Drops the column of a purged field, its values with it.
     */
    public function dropColumn(ObjectDefinitionDto $object, FieldDefinitionDto $field): SchemaPlan;
}
