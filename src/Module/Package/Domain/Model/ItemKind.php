<?php

declare(strict_types=1);

namespace App\Module\Package\Domain\Model;

/**
 * The items of a package that carry an id of their own. Translations do not: their keys name
 * the items they belong to.
 */
enum ItemKind: string
{
    case Object = 'object';
    case Field = 'field';
    case View = 'view';
    case Form = 'form';
    /** A workflow: its local id is the workflow's. */
    case Workflow = 'workflow';
    /** A role: its local id is the role's name, the RBAC item's primary key. */
    case Role = 'role';
    /** A section of the navigation: its local id is the section's. */
    case Section = 'section';
    /** A dashboard: its local id is the dashboard's. */
    case Dashboard = 'dashboard';
    /** A block of the pages: its local id is the block's. */
    case Block = 'block';
}
