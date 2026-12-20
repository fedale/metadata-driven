<?php

declare(strict_types=1);

namespace App\Module\Assistant\Application;

/**
 * What the assistant's loop tells the page as it goes (the controller sends each as a server-sent
 * event).
 */
interface AssistantEvents
{
    /** A piece of the reply's text, as it comes. */
    public function text(string $text): void;

    /** A reply finished: its whole text, once, to show in place of the pieces. */
    public function reply(string $text): void;

    /**
     * A tool call: running, then done or failed; or declined by the member.
     *
     * @param 'running'|'done'|'error'|'declined' $status
     */
    public function tool(string $id, string $name, string $title, string $status): void;

    /**
     * Tool calls waiting for the member's yes or no.
     *
     * @param list<array{id: string, name: string, title: string, arguments: mixed, destructive: bool}> $calls
     */
    public function confirm(array $calls): void;

    /** Something the member should know: the month's budget spent, a refusal, a failure. */
    public function notice(string $message): void;
}
