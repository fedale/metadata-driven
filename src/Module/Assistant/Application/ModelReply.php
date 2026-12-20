<?php

declare(strict_types=1);

namespace App\Module\Assistant\Application;

use App\Module\Assistant\Domain\Block;

/**
 * A reply of the model: its blocks in the assistant's format (a provider's own among them, to be
 * sent back to it), why it stopped, and the tokens the request used, as the provider counts them.
 */
final readonly class ModelReply
{
    /** It answered. */
    public const string END = 'end';

    /** It calls tools, waiting for their results. */
    public const string TOOL_CALLS = 'tool_calls';

    /** Cut off: the reply reached the most tokens it may have. */
    public const string MAX_TOKENS = 'max_tokens';

    /** Its safeguards declined: nothing of it is kept. */
    public const string REFUSAL = 'refusal';

    /**
     * @param list<array<string, mixed>> $content
     * @param self::*                    $stopReason
     */
    public function __construct(
        public array $content,
        public string $stopReason,
        public int $tokens,
    ) {
    }

    /**
     * @return list<array<string, mixed>> its tool_call blocks
     */
    public function toolCalls(): array
    {
        return array_values(array_filter($this->content, static fn (array $block): bool => Block::TOOL_CALL === ($block['type'] ?? null)));
    }
}
