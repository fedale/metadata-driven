<?php

declare(strict_types=1);

namespace App\Module\Messaging\Contract;

/**
 * What a message may name with "@".
 */
enum ReferenceKind: string
{
    case Member = 'member';
    case Object = 'object';
    case View = 'view';
    /** Its id is its object's and its own: "<object id>:<record id>". */
    case Record = 'record';
    case Dashboard = 'dashboard';
    case Workflow = 'workflow';
}
