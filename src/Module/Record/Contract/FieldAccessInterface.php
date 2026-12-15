<?php

declare(strict_types=1);

namespace App\Module\Record\Contract;

use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;

/**
 * Which fields whoever reads or writes now may read and write (docs/access.md, "Restricting a
 * field"): every field, unless restricted. With no one signed in, nothing is restricted; within
 * asRole(), the role's permissions decide, signed in or not. A field left out of the read
 * policy's list of the reader's roles (docs/access.md, "Conditional permissions") is unreadable.
 */
interface FieldAccessInterface
{
    public function canRead(ObjectDefinitionDto $object, FieldDefinitionDto $field): bool;

    public function canWrite(ObjectDefinitionDto $object, FieldDefinitionDto $field): bool;

    /**
     * Runs the work with the fields restricted as for whoever holds the role, and no one else:
     * what a workflow's step acting as a role reads and writes (the records it returns, the
     * fields it filters on, the values it writes).
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function asRole(string $role, callable $work): mixed;
}
