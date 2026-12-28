<?php

declare(strict_types=1);

namespace App\Module\Realtime\Contract;

/**
 * What changed. The values are known to the pages' scripts (assets/realtime.js).
 */
enum RealtimeSignal: string
{
    /** A conversation of theirs: "id" and "revision". */
    case Conversation = 'conversation';
    /** Their notifications. */
    case Notification = 'notification';
}
