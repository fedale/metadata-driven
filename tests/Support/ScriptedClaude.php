<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Assistant\Application\ClaudeModel;
use App\Module\Assistant\Application\ModelFailed;
use App\Module\Assistant\Application\ModelReply;

/**
 * The model of the tests: the replies they script, given in order, and the requests it was sent,
 * for them to read.
 */
final class ScriptedClaude implements ClaudeModel
{
    /** @var list<ModelReply|ModelFailed> */
    private array $replies = [];

    /** @var list<array{system: string, tools: list<array<string, mixed>>, messages: list<array<string, mixed>>}> */
    public array $requests = [];

    public bool $configured = true;

    public function configured(): bool
    {
        return $this->configured;
    }

    /**
     * A reply of text only.
     */
    public function says(string $text, int $tokens = 100): self
    {
        $this->replies[] = new ModelReply([['type' => 'thinking', 'thinking' => '', 'signature' => 'sig'], ['type' => 'text', 'text' => $text]], 'end_turn', $tokens);

        return $this;
    }

    /**
     * A reply calling tools: [name, input] each, their ids toolu_<n>.
     *
     * @param list<array{string, array<string, mixed>|\stdClass}> $calls
     */
    public function calls(array $calls, string $text = '', int $tokens = 100): self
    {
        $content = [['type' => 'thinking', 'thinking' => '', 'signature' => 'sig']];
        if ('' !== $text) {
            $content[] = ['type' => 'text', 'text' => $text];
        }
        foreach ($calls as [$name, $input]) {
            $content[] = ['type' => 'tool_use', 'id' => 'toolu_'.(\count($this->replies) + 1).'_'.$name, 'name' => $name, 'input' => $input];
        }
        $this->replies[] = new ModelReply($content, 'tool_use', $tokens);

        return $this;
    }

    public function refuses(): self
    {
        $this->replies[] = new ModelReply([], 'refusal', 10);

        return $this;
    }

    public function fails(string $message): self
    {
        $this->replies[] = new ModelFailed($message);

        return $this;
    }

    public function reply(string $system, array $tools, array $messages, callable $onText): ModelReply
    {
        $this->requests[] = ['system' => $system, 'tools' => $tools, 'messages' => $messages];
        $reply = array_shift($this->replies) ?? throw new \LogicException('The test scripted no more replies.');
        if ($reply instanceof ModelFailed) {
            throw $reply;
        }
        foreach ($reply->content as $block) {
            if ('text' === ($block['type'] ?? null) && \is_string($block['text'] ?? null)) {
                $onText($block['text']);
            }
        }

        return $reply;
    }
}
