<?php

declare(strict_types=1);

namespace App\Module\Realtime\Contract;

/**
 * Tells the open pages of members that something of theirs changed (docs/architecture.md, "Real
 * time"). A signal says what changed, never its content: the page asks the application, which
 * checks who asks. It may be lost, so a page also asks by itself, now and then.
 */
interface RealtimeInterface
{
    /**
     * Whether anyone can be told: a hub is set. Without one, signal() does nothing.
     */
    public function isAvailable(): bool;

    /**
     * Sent once the request, the queue's message or the command has ended, so never before its
     * writes are there to read.
     *
     * @param list<string>              $userIds of members of the current workspace
     * @param array<string, string|int> $data    ids and counters only, no text
     */
    public function signal(array $userIds, RealtimeSignal $signal, array $data = []): void;
}
