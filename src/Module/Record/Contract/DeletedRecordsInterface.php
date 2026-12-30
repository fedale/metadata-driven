<?php

declare(strict_types=1);

namespace App\Module\Record\Contract;

use App\Module\Metadata\Contract\Exception\ObjectDefinitionNotFound;
use App\Module\Record\Contract\Dto\RecordRestored;
use App\Module\Record\Contract\Exception\RecordNotFound;
use App\Module\Record\Contract\Exception\RecordRestoreRefused;

/**
 * The records deleted, which stay in their tables.
 */
interface DeletedRecordsInterface
{
    /**
     * Brings a deleted record back, with the records its deletion cascaded to (docs/history.md, "Bringing a deleted record back"):
     * those still pointing at it, deleted in the same moment. All or nothing, but for these: one
     * pointing at another record deleted since stays deleted.
     *
     * A relation to a record deleted since is emptied, as its delete rule (set_null) would have
     * done; with any other rule the record is refused, the one it points at coming back first.
     * The relations and the links of other records its deletion emptied stay empty.
     *
     * No event is raised: no workflow runs. The permission to delete is the caller's to check,
     * on the object and on those a deletion cascades to; the record policies are checked here.
     *
     * @throws ObjectDefinitionNotFound
     * @throws RecordNotFound           no deleted record of this id, among those the user may read
     * @throws RecordRestoreRefused
     */
    public function restore(string $objectName, string $id): RecordRestored;

    /**
     * Empties the unique fields of a deleted record, the archived ones too: their values, reserved until
     * then (docs/field-types.md), can be used again. For records that are nobody's, written again
     * later: a package's samples. A live record, or none, is left as it is.
     *
     * @throws ObjectDefinitionNotFound
     */
    public function releaseUniqueValues(string $objectName, string $id): void;
}
