<?php

declare(strict_types=1);

namespace App\Module\Assistant\Application;

/**
 * The model the assistant talks to, whatever its provider: the one ASSISTANT_DSN names
 * (Infrastructure\Model\ConfiguredChatModel, over an adapter per protocol), a scripted one in the
 * tests. It speaks the assistant's own format (Domain\Block) and turns it into its API's.
 */
interface ChatModel
{
    /** Whether it can answer: the installation set ASSISTANT_DSN, and it is understood. */
    public function configured(): bool;

    /**
     * What answers, "claude-opus-5-5 (anthropic)"; when not configured, why not.
     */
    public function describe(): string;

    /**
     * The model's name, "claude-opus-5-5": the history names the assistant so.
     */
    public function name(): string;

    /**
     * One request: the reply, its text given to $onText as it comes.
     *
     * @param list<array<string, mixed>> $tools    {name, description, input_schema}
     * @param list<array<string, mixed>> $messages {role, content}, in the assistant's format
     * @param callable(string): void     $onText
     *
     * @throws ModelFailed
     */
    public function reply(string $system, array $tools, array $messages, callable $onText): ModelReply;
}
