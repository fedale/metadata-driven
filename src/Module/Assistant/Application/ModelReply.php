<?php

declare(strict_types=1);

namespace App\Module\Assistant\Application;

/**
 * A reply of the model: its content blocks as the Messages API gives them (to be sent back
 * unchanged), why it stopped, and the tokens the request used.
 */
final readonly class ModelReply
{
    /**
     * @param list<array<string, mixed>> $content
     * @param string                     $stopReason end_turn, tool_use, max_tokens, refusal, ...
     */
    public function __construct(
        public array $content,
        public string $stopReason,
        public int $tokens,
    ) {
    }

    /**
     * @return list<array<string, mixed>> its tool_use blocks
     */
    public function toolCalls(): array
    {
        return array_values(array_filter($this->content, static fn (array $block): bool => 'tool_use' === ($block['type'] ?? null)));
    }
}
