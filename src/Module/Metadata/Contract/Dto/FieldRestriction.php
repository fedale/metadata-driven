<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract\Dto;

/**
 * Who may read or write a field, beyond its object's rights: a restricted field takes the field's
 * own permissions too. Reading is never restricted without writing: a field nobody may read is
 * written blind by nobody.
 */
enum FieldRestriction: string
{
    /** Read by whoever reads its object; written only with the field's write permission. */
    case Write = 'write';

    /** Read only with the field's read permission, written only with its write permission too. */
    case Read = 'read';
}
