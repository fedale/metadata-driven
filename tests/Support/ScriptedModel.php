<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Assistant\Application\ChatModel;
use App\Module\Assistant\Application\ModelFailed;
use App\Module\Assistant\Application\ModelReply;
use App\Module\Assistant\Domain\Block;

/**
 * The model of the tests: the replies they script, given in order, and the requests it was sent,
 * for them to read. Each reply opens with a block of its own provider, "scripted", as Claude's
 * thinking would.
 */
final class ScriptedModel implements ChatModel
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

    public function name(): string
    {
        return 'scripted-1';
    }

    public function describe(): string
    {
        return $this->configured ? 'scripted-1 (scripted)' : 'the installation sets no ASSISTANT_DSN.';
    }

    /**
     * A reply of text only.
     */
    public function says(string $text, int $tokens = 100): self
    {
        $this->replies[] = new ModelReply([self::thinking(), Block::text($text)], ModelReply::END, $tokens);

        return $this;
    }

    /**
     * A reply calling tools: [name, input] each, their ids call_<n>_<name>.
     *
     * @param list<array{string, array<string, mixed>|\stdClass}> $calls
     */
    public function calls(array $calls, string $text = '', int $tokens = 100): self
    {
        $content = [self::thinking()];
        if ('' !== $text) {
            $content[] = Block::text($text);
        }
        foreach ($calls as [$name, $input]) {
            $content[] = Block::toolCall('call_'.(\count($this->replies) + 1).'_'.$name, $name, $input);
        }
        $this->replies[] = new ModelReply($content, ModelReply::TOOL_CALLS, $tokens);

        return $this;
    }

    public function refuses(): self
    {
        $this->replies[] = new ModelReply([], ModelReply::REFUSAL, 10);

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
            if (Block::TEXT === ($block['type'] ?? null) && \is_string($block['text'] ?? null)) {
                $onText($block['text']);
            }
        }

        return $reply;
    }

    /**
     * @return array{type: 'provider', provider: string, data: array<string, mixed>}
     */
    private static function thinking(): array
    {
        return Block::provider('scripted', ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig']);
    }
}
