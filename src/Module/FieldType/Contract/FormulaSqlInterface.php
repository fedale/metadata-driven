<?php

declare(strict_types=1);

namespace App\Module\FieldType\Contract;

use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;

/**
 * The generated column of a formula field, for the Schema module: its SQL type and its expression,
 * compiled from the formula against the object's fields (a formula read by another one written in
 * it: a generated column cannot read another).
 */
interface FormulaSqlInterface
{
    /**
     * @return array{type: string, expression: string, signature: string} the column's SQL type
     *                                                                    (numeric(18,2), text, boolean, date), its expression, and a
     *                                                                    hash of both that a rename leaves as it is (the fields by
     *                                                                    their ids): when it changes, the column is made again
     *
     * @throws \DomainException the formula no longer fits the object's fields
     */
    public function generatedColumn(ObjectDefinitionDto $object, FieldDefinitionDto $field): array;
}
