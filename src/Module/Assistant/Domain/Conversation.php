<?php

declare(strict_types=1);

namespace App\Module\Assistant\Domain;

/**
 * A member's conversation with the assistant in the application (docs/assistant.md): its
 * messages in the assistant's own format (Block), never edited, only added to (a provider's own
 * blocks among them, Claude's thinking with its signature); and the tool calls of its last reply
 * waiting for the member's yes or no, if any.
 */
final class Conversation
{
    /**
     * @param list<array<string, mixed>>      $messages {role: user|assistant, content: a string or Block's blocks}
     * @param list<array<string, mixed>>|null $pending  the tool_call blocks waiting for a decision
     */
    public function __construct(
        public readonly string $id,
        public readonly string $owner,
        public string $title,
        public array $messages,
        public ?array $pending,
        public readonly \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $updatedAt,
    ) {
    }

    /**
     * @param string|list<array<string, mixed>> $content
     */
    public function add(string $role, string|array $content): void
    {
        $this->messages[] = ['role' => $role, 'content' => $content];
        $this->updatedAt = new \DateTimeImmutable();
    }

    /**
     * The tool_call blocks of the last message, if it is the assistant's: calls still owed their results.
     *
     * @return list<array<string, mixed>>
     */
    public function unansweredCalls(): array
    {
        $last = $this->messages[array_key_last($this->messages) ?? 0] ?? null;
        if (null === $last || 'assistant' !== $last['role'] || !\is_array($last['content'])) {
            return [];
        }

        return ApiJson::objects(array_filter($last['content'], static fn (mixed $block): bool => \is_array($block) && Block::TOOL_CALL === ($block['type'] ?? null)));
    }
}
