<?php

declare(strict_types=1);

namespace App\Module\Package\Application\Samples;

/**
 * A record pointing at another, and what deleting that other one does to it.
 *
 * @internal used by SampleRemover
 */
final readonly class Pointer
{
    /** It is deleted too. */
    public const string DELETED = 'deleted';
    /** It stays, without the reference. */
    public const string EMPTIED = 'emptied';
    /** The other one cannot be deleted while it is there. */
    public const string HOLDS = 'holds';

    /** Nothing: its object or its field is archived, which no delete looks at. Restored, it would point at nothing. */
    public const string UNSEEN = 'unseen';

    /**
     * @param self::* $effect
     */
    public function __construct(
        public RecordKey $record,
        public string $effect,
    ) {
    }
}
