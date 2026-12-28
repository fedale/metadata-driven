<?php

declare(strict_types=1);

namespace App\Module\Messaging\Contract\Dto;

/**
 * A message a workflow writes in the name of a member, whoever activated it.
 */
final readonly class WorkflowMessage
{
    /**
     * @param string       $from     the email of the member it comes from
     * @param string       $workflow the workflow's name, shown with the message
     * @param list<string> $to       the emails of those it goes to, each in the conversation the two
     *                               hold; none when it goes to a group
     * @param string|null  $group    the id of a group the member is in
     * @param string       $text     Markdown, what it names with "@" as tokens
     */
    public function __construct(
        public string $from,
        public string $workflow,
        public array $to,
        public ?string $group,
        public string $text,
    ) {
    }
}
