<?php

declare(strict_types=1);

namespace App\Module\Record\Contract;

use App\Module\Record\Contract\Dto\RecordPanel;

/**
 * What other modules show on a record's page, each a card loaded in a frame of its own (the
 * portal access of a portal object's record): the Record module places them, knowing nothing of
 * what they hold. Implementations are tagged "app.record_panels" automatically.
 */
interface RecordPanelsInterface
{
    /**
     * The panels the current user may see on the record's page, its read already checked.
     *
     * @return list<RecordPanel>
     */
    public function panelsFor(string $objectName, string $recordId): array;
}
