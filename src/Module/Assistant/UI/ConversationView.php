<?php

declare(strict_types=1);

namespace App\Module\Assistant\UI;

use App\Module\Assistant\Application\AssistantTools;
use App\Module\Assistant\Domain\Block;
use App\Module\Assistant\Domain\Conversation;

/**
 * A conversation as the panel shows it: the member's messages, the assistant's replies (their
 * Markdown as HTML), its tool calls and how each went; and the calls waiting for a decision.
 * Thinking, and the tools' results, are not shown.
 */
final readonly class ConversationView
{
    public function __construct(
        private AssistantTools $tools,
        private AssistantMarkdown $markdown,
    ) {
    }

    /**
     * @return array{id: string, title: string, items: list<array<string, mixed>>, pending: list<array<string, mixed>>}
     */
    public function of(Conversation $conversation, string $host): array
    {
        $items = [];
        $calls = [];
        foreach ($conversation->messages as $message) {
            $content = $message['content'] ?? null;
            if ('user' === ($message['role'] ?? null)) {
                if (\is_string($content)) {
                    $items[] = ['kind' => 'user', 'text' => $content];
                    continue;
                }
                foreach (\is_array($content) ? $content : [] as $block) {
                    $answered = \is_array($block) && \is_string($block['call_id'] ?? null) ? ($calls[$block['call_id']] ?? null) : null;
                    if (\is_array($block) && Block::TOOL_RESULT === ($block['type'] ?? null) && null !== $answered) {
                        $items[$answered]['status'] = AssistantTools::DECLINED === ($block['content'] ?? null)
                            ? 'declined'
                            : (true === ($block['is_error'] ?? false) ? 'error' : 'done');
                    } elseif (\is_array($block) && Block::TEXT === ($block['type'] ?? null) && \is_string($block['text'] ?? null)) {
                        $items[] = ['kind' => 'user', 'text' => $block['text']];
                    }
                }
                continue;
            }
            foreach (\is_array($content) ? $content : [] as $block) {
                if (!\is_array($block)) {
                    continue;
                }
                if (Block::TEXT === ($block['type'] ?? null) && \is_string($block['text'] ?? null) && '' !== trim($block['text'])) {
                    $items[] = ['kind' => 'assistant', 'html' => $this->markdown->toHtml($block['text'], $host)];
                } elseif (Block::TOOL_CALL === ($block['type'] ?? null)) {
                    $name = \is_string($block['name'] ?? null) ? $block['name'] : '';
                    $calls[\is_string($block['id'] ?? null) ? $block['id'] : ''] = \count($items);
                    $items[] = ['kind' => 'tool', 'id' => $block['id'] ?? '', 'name' => $name, 'title' => $this->tools->title($name), 'status' => 'waiting'];
                }
            }
        }
        $pending = [];
        foreach ($conversation->pending ?? [] as $call) {
            $name = \is_string($call['name'] ?? null) ? $call['name'] : '';
            if (!$this->tools->runsAlone($name)) {
                $pending[] = self::call([
                    'id' => \is_string($call['id'] ?? null) ? $call['id'] : '',
                    'name' => $name,
                    'title' => $this->tools->title($name),
                    'arguments' => $call['input'] ?? null,
                    'destructive' => true === $this->tools->find($name)?->destructive(),
                ]);
            }
        }

        return ['id' => $conversation->id, 'title' => $conversation->title, 'items' => $items, 'pending' => $pending];
    }

    /**
     * A call waiting, as the panel shows it: its arguments as indented JSON.
     *
     * @param array{id: string, name: string, title: string, arguments: mixed, destructive: bool} $call
     *
     * @return array{id: string, name: string, title: string, arguments: string, destructive: bool}
     */
    public static function call(array $call): array
    {
        $arguments = json_encode($call['arguments'], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE);

        return ['id' => $call['id'], 'name' => $call['name'], 'title' => $call['title'], 'arguments' => false === $arguments ? '' : $arguments, 'destructive' => $call['destructive']];
    }
}
