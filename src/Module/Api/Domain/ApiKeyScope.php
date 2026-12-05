<?php

declare(strict_types=1);

namespace App\Module\Api\Domain;

/**
 * What a personal token may do, within its member's own rights (docs/api.md, "Personal
 * tokens"). A workspace key writes as far as its role does.
 */
enum ApiKeyScope: string
{
    /** GET (and HEAD) only: any other request is refused. */
    case Read = 'read';
    case Write = 'write';
}
