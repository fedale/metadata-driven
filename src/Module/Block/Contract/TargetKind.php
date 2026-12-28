<?php

declare(strict_types=1);

namespace App\Module\Block\Contract;

/**
 * What an item of a workspace's menu may open: the key it is written under.
 */
enum TargetKind: string
{
    case Object = 'object';
    /** A grid view, named "<object>.<view>". */
    case View = 'view';
    case Form = 'form';
    case Dashboard = 'dashboard';
    /** A page of the application, by a name its module gives it: never its route's. */
    case Page = 'page';
    /** An address elsewhere: no module's. */
    case Url = 'url';
}
