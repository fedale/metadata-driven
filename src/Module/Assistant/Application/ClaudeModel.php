<?php

declare(strict_types=1);

namespace App\Module\Assistant\Application;

/**
 * The model the assistant talks to: the Claude API (AnthropicClaude), a scripted one in the tests.
 */
interface ClaudeModel
{
    /** Whether it can answer: the installation set its API key. */
    public function configured(): bool;

    /**
     * One request: the reply, its text given to $onText as it comes.
     *
     * @param list<array<string, mixed>> $tools    {name, description, input_schema}
     * @param list<array<string, mixed>> $messages as the Messages API takes them
     * @param callable(string): void     $onText
     *
     * @throws ModelFailed
     */
    public function reply(string $system, array $tools, array $messages, callable $onText): ModelReply;
}
