<?php

declare(strict_types=1);

namespace App\Module\Record\Application\Activity;

use Fedale\GridviewBundle\Contract\GridDataSourceInterface;

/**
 * The activity of the workspace's records, for the grid of /admin/history, as its reader may read
 * it (docs/history.md, "Who sees what"): the lines of the objects whose records they may read,
 * an update only when it changed a field they may read.
 *
 * Each row: "id", "at" (a \DateTimeImmutable), "object" (its name), "objectLabel", "recordId",
 * "recordLabel" (null for a record deleted since), "action", "actor", "path", "pathLabel" (as
 * RecordHistory::pathLabel() shows it), "fields" (the labels of the fields changed the reader
 * may read). Filtered on "at" (dates in the reader's time zone), "object", "action", "path"
 * (Eq, In), "actor" and "pathLabel" (texts); searched on actor and pathLabel; sorted on "at",
 * "object", "action", "actor", "path".
 */
interface ActivityGridSource extends GridDataSourceInterface
{
}
