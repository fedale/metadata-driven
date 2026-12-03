<?php

declare(strict_types=1);

namespace App\Module\Admin\Application\SystemLog;

use Fedale\GridviewBundle\Contract\GridDataSourceInterface;

/**
 * The lines of the system admins' log, for the console's grid.
 *
 * Each row: "id", "at" (a \DateTimeImmutable), "actor", "action", "outcome", "workspace" (the
 * slug, null for a system-wide action), and "subject", "details", "source" (maps). Filtered on
 * "at" (dates in the reader's time zone), "actor", "action", "workspace" (texts) and "outcome"
 * (Eq, In); searched on actor, action and workspace; sorted on "at", "actor", "action",
 * "workspace", "outcome".
 */
interface SystemAdminLogSource extends GridDataSourceInterface
{
    public const array OUTCOMES = ['done', 'refused', 'failed'];
}
