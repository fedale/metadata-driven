<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Uninstall;

/**
 * Ends the transaction of a preview, rolling it back.
 *
 * @internal used by PackageUninstaller
 */
final class PreviewCompleted extends \RuntimeException
{
    public function __construct(
        public readonly UninstallReport $report,
    ) {
        parent::__construct('The preview went through: rolled back.');
    }
}
