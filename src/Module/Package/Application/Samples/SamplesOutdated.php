<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Samples;

/**
 * What would be removed is no longer what the user confirmed: nothing was, and they are shown it
 * again.
 */
final class SamplesOutdated extends \RuntimeException
{
    public function __construct(
        public readonly SamplesReport $report,
    ) {
        parent::__construct('What would be removed changed since it was confirmed.');
    }
}
