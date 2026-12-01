<?php

declare(strict_types=1);

namespace App\Module\FieldType\Domain\Formula\Node;

/**
 * A part of a parsed formula; $offset is where it starts in the formula's text, for the errors.
 */
interface Node
{
    public function offset(): int;
}
