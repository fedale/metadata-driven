<?php

declare(strict_types=1);

namespace App\Module\Messaging\Contract;

use App\Module\Messaging\Contract\Dto\WorkflowMessage;
use App\Module\Messaging\Contract\Exception\WorkflowMessageRefused;

/**
 * The messages a workflow sends (docs/workflows.md, "Messages"): as the member who activated it, who
 * must be able to write each of them, and marked with the workflow's name.
 */
interface WorkflowMessagesInterface
{
    /** The most characters of a message. */
    public const int MAX_TEXT = 5000;

    /**
     * The groups of who is signed in, those a workflow they activate may write to.
     *
     * @return array<string, string> id => name, by name
     */
    public function groups(): array;

    /**
     * How a value of the data is written in a message: as text, never as Markdown nor as the
     * name of something. Who wrote it is not who the message comes from.
     */
    public function asText(string $value): string;

    /**
     * The token naming a record in a message. Each reader sees its name only if they may read it.
     */
    public function recordToken(string $objectId, string $recordId): string;

    /**
     * Whom the message would reach, nothing sent: the emails among its "to", or, for a group, those
     * of its other participants who may read it.
     *
     * @return list<string>
     *
     * @throws WorkflowMessageRefused
     */
    public function reached(WorkflowMessage $message): array;

    /**
     * Sends it. A conversation that can't be written to any more is left out, and logged.
     */
    public function send(WorkflowMessage $message): void;
}
