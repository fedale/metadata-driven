<?php

declare(strict_types=1);

namespace App\Module\Record\Domain\Repository;

use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;

interface FileReferences
{
    /**
     * The file fields of a record holding the file, with their objects. Records in the bin,
     * archived fields and records out of the reader's read scope do not count: nobody, or not
     * the reader, may read the file through them.
     *
     * @return list<array{ObjectDefinitionDto, FieldDefinitionDto}>
     */
    public function fieldsHolding(string $fileId): array;
}
