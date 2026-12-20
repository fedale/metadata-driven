<?php

declare(strict_types=1);

namespace App\Module\Assistant\Domain;

/**
 * A member's conversation with the assistant in the application (docs/assistant.md): its
 * messages as the Claude API takes them back, never edited, only added to (the thinking blocks
 * and their signatures among them); and the tool calls of its last reply waiting for the
 * member's yes or no, if any.
 */
final class Conversation
{
    /**
     * @param list<array<string, mixed>>      $messages {role, content}, as the Messages API has them
     * @param list<array<string, mixed>>|null $pending  the tool_use blocks waiting for a decision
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
     * The tool_use blocks of the last message, if it is the assistant's: calls still owed their results.
     *
     * @return list<array<string, mixed>>
     */
    public function unansweredCalls(): array
    {
        $last = $this->messages[array_key_last($this->messages) ?? 0] ?? null;
        if (null === $last || 'assistant' !== $last['role'] || !\is_array($last['content'])) {
            return [];
        }

        return ApiJson::objects(array_filter($last['content'], static fn (mixed $block): bool => \is_array($block) && 'tool_use' === ($block['type'] ?? null)));
    }
}
