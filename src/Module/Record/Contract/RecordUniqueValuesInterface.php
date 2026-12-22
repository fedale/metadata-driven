<?php

declare(strict_types=1);

namespace App\Module\Record\Contract;

use App\Module\Metadata\Contract\Exception\ObjectDefinitionNotFound;

/**
 * The live record whose unique field holds a value, **whoever reads**: no read policy, no field
 * restriction applies. For the system's own lookups only, whose answer no user sees as is: a
 * portal's sign-in finds the record of the username typed before anyone is signed in (or while
 * someone of another portal is). A caller showing records to a user reads them through
 * RecordFinderInterface instead.
 */
interface RecordUniqueValuesInterface
{
    /**
     * The id of the live record whose field holds exactly the value, compared as text; null when
     * none does, or when the field is not unique (a value would not name one record).
     *
     * @throws ObjectDefinitionNotFound
     * @throws \InvalidArgumentException the object has no such field
     */
    public function idOf(string $objectName, string $fieldName, string $value): ?string;
}
