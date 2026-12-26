<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Uninstall;

/**
 * What would be deleted is no longer what the user confirmed: nothing was, and they are shown it
 * again.
 */
final class PreviewOutdated extends \RuntimeException
{
    public function __construct(
        public readonly UninstallReport $report,
    ) {
        parent::__construct('What would be deleted changed since it was confirmed.');
    }
}
