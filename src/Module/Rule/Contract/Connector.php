<?php

declare(strict_types=1);

namespace App\Module\Rule\Contract;

/**
 * How a group joins its conditions: all of them (AND) or any (OR). An empty group of all holds
 * (nothing is required), an empty group of any doesn't (nothing allows).
 */
enum Connector: string
{
    case All = 'all';
    case Any = 'any';
}
