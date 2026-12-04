<?php

declare(strict_types=1);

namespace App\Module\Access\Contract;

/**
 * What a restricted field's permissions allow: reading its value, writing it.
 */
enum FieldAction: string
{
    case Read = 'read';
    case Write = 'write';
}
