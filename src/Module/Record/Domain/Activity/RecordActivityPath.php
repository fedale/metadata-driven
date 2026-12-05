<?php

declare(strict_types=1);

namespace App\Module\Record\Domain\Activity;

/**
 * Through what a record was written (docs/internal/audit-timeline-plan.md, decision 5).
 */
enum RecordActivityPath: string
{
    /** Someone signed in, through a page of the application. */
    case Form = 'form';
    case Import = 'import';
    /** A workflow's run: path_ref is the run's id. */
    case Workflow = 'workflow';
    /** A package's seeds or upgrades. */
    case Package = 'package';
    case Command = 'command';
    /** No one: a write of the application itself. */
    case System = 'system';
    /** A record changed by the delete of another (a relation's set_null, a link removed). */
    case Cascade = 'cascade';
}
