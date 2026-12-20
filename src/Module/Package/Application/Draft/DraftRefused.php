<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Draft;

/**
 * A change of a draft that cannot be made: a name or a path out of the rules, too many files, or
 * too large.
 */
final class DraftRefused extends \RuntimeException
{
}
