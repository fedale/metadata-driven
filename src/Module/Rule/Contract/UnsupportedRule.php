<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

/**
 * A valid rule the SQL compiler can't write: a comparison on a list field (its storage is the
 * consumer's, so no single SQL fits it). Evaluated in PHP, the same rule holds as it should.
 */
final class UnsupportedRule extends \LogicException
{
}
