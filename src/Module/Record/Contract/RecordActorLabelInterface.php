<?php

declare(strict_types=1);

namespace App\Module\Record\Contract;

/**
 * Names an actor of the records' history that is not a member's email: the history keeps the
 * identifier of whoever made the change (record_activity.actor), and another module may know a
 * better name for the identifiers of its own (the portal's "portal:<id>" by its person's record).
 *
 * Asked by RecordActors as a history is shown, never as it is written: the line keeps the
 * identifier, the name follows the record as it is today.
 */
interface RecordActorLabelInterface
{
    public const string TAG = 'app.record_actor_labels';

    /**
     * The actor's name as the current reader may see it, or null when the identifier is none of
     * this provider's (the next one is asked, the identifier shown as it is if none knows it).
     */
    public function label(string $actor): ?string;
}
