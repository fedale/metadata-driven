<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Uninstall;

/**
 * How long an uninstall waits for whoever is using what it deletes. Dropping a table waits for
 * every transaction reading it, and whoever comes after waits for the drop: without a limit, one
 * long read would hold the pages of the whole workspace.
 */
interface LockTimeout
{
    /**
     * From here to the end of the current transaction, waiting too long for a lock fails.
     */
    public function limit(): void;

    /**
     * Whether an operation failed because something else held what it needed.
     */
    public function isCauseOf(\Throwable $e): bool;
}
