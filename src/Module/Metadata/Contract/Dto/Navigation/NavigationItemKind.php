<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract\Dto\Navigation;

/**
 * What an item of the navigation opens: an object's records, a form to fill in, a grid view
 * of an object, a dashboard.
 */
enum NavigationItemKind: string
{
    case Object = 'object';
    case Form = 'form';
    case View = 'view';
    case Dashboard = 'dashboard';
}
