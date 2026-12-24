<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Domain\Model;

enum FilterType: string
{
    /** The dates in a period: this month, last year, from a day to another. */
    case Period = 'period';
    /** The records pointing at the record chosen. */
    case Record = 'record';
    /** One of the options of a select, a status or a yes/no. */
    case Choice = 'choice';
}
