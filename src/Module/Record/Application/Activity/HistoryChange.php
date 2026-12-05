<?php

declare(strict_types=1);

namespace App\Module\Record\Application\Activity;

/**
 * A field's change in a record's history, its values ready to show.
 */
final readonly class HistoryChange
{
    /** A value given on create: $new only. */
    public const string SET = 'set';
    /** From $old to $new. */
    public const string CHANGE = 'change';
    /** A write-only value (a password): changed, never shown. */
    public const string SECRET = 'secret';
    /** A many-to-many field: the records linked ($added) and unlinked ($removed). */
    public const string LINKS = 'links';

    /**
     * @param list<HistoryValue> $added
     * @param list<HistoryValue> $removed
     * @param string|null        $transition the name of the transition taken, on a status
     */
    public function __construct(
        public string $label,
        public string $kind,
        public ?HistoryValue $old = null,
        public ?HistoryValue $new = null,
        public array $added = [],
        public array $removed = [],
        public ?string $transition = null,
        /** The field's machine name (its label, $label, as the page shows it). */
        public ?string $field = null,
    ) {
    }
}
