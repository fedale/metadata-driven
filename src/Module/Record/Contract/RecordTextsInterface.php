<?php

declare(strict_types=1);

namespace App\Module\Record\Contract;

use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Record\Contract\Dto\RecordGroup;
use App\Module\Record\Contract\Dto\RecordGrouping;
use App\Module\Record\Contract\Dto\RecordMeasure;
use App\Module\Record\Contract\Dto\RecordOutput;

/**
 * Values as texts for whoever reads now, as the grid shows them: dates and numbers in their
 * formats, an option by its label, a related record by its name (by a short form of its id when
 * its name is not theirs to read). The labels are those of the object given: the localized
 * registry's, for a page. An empty value is an empty text.
 */
interface RecordTextsInterface
{
    /**
     * @param list<RecordOutput> $records
     * @param list<string>       $fields  field names; a file or a password has no text here
     *
     * @return list<array<string, string>> for each record, the texts by field name
     */
    public function ofRecords(ObjectDefinitionDto $object, array $records, array $fields): array;

    /**
     * What the records of each group share: a value, or a period ("March 2026").
     *
     * @param list<RecordGroup> $groups
     *
     * @return list<string>
     */
    public function ofGroups(ObjectDefinitionDto $object, RecordGrouping $grouping, array $groups): array;

    public function ofMeasure(ObjectDefinitionDto $object, RecordMeasure $measure, string|int|null $value): string;
}
