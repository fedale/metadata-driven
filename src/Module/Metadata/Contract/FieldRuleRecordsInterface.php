<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract;

/**
 * Port implemented by the module owning the records: before a field becomes required or unique,
 * whether the records already follow the rule.
 *
 * It answers yes or no, never how many records nor which: whoever changes the model may not be
 * allowed to read them.
 */
interface FieldRuleRecordsInterface
{
    /**
     * Whether a live record has no value in the field, among those the field applies to (its
     * condition holds, or it has none).
     */
    public function someLackAValue(string $objectName, string $fieldName): bool;

    /**
     * Whether two records hold the same value in the field, the deleted ones counted: the unique
     * index of a single field holds their values too.
     */
    public function someShareAValue(string $objectName, string $fieldName): bool;
}
