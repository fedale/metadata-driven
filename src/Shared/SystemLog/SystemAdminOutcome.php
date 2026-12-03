<?php

declare(strict_types=1);

namespace App\Shared\SystemLog;

/**
 * How a system admin's action ended.
 */
enum SystemAdminOutcome: string
{
    case Done = 'done';
    /** Not allowed or not valid: nothing changed. */
    case Refused = 'refused';
    /** Allowed, but an error stopped it. */
    case Failed = 'failed';
}
