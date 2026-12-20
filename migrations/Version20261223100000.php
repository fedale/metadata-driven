<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The assistant's conversations in its own format, whatever the model
 * (docs/internal/assistant-providers-plan.md): the Messages API's tool_use and tool_result blocks
 * become tool_call {id, name, input} and tool_result {call_id, content, is_error}, its text stays
 * text, and any other block (Claude's thinking, with its signature) becomes a provider block of
 * anthropic, sent back to Claude only. The calls waiting for a decision follow.
 */
final class Version20261223100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The assistant\'s conversations in its own format, whatever the model';
    }

    public function up(Schema $schema): void
    {
        $this->convert(self::upConversation(...));
    }

    public function down(Schema $schema): void
    {
        $this->convert(self::downConversation(...));
    }

    /**
     * One block of the Messages API in the assistant's format.
     */
    public static function upBlock(\stdClass $block): \stdClass
    {
        return match ($block->type ?? null) {
            'text' => (object) ['type' => 'text', 'text' => $block->text ?? ''],
            'tool_use' => (object) ['type' => 'tool_call', 'id' => $block->id ?? '', 'name' => $block->name ?? '', 'input' => $block->input ?? new \stdClass()],
            'tool_result' => property_exists($block, 'call_id') ? $block : (object) ['type' => 'tool_result', 'call_id' => $block->tool_use_id ?? '', 'content' => \is_string($block->content ?? null) ? $block->content : '', 'is_error' => true === ($block->is_error ?? false)],
            'tool_call', 'provider' => $block,
            default => (object) ['type' => 'provider', 'provider' => 'anthropic', 'data' => $block],
        };
    }

    /**
     * One block of the assistant's format back in the Messages API's; another provider's is null.
     */
    public static function downBlock(\stdClass $block): ?\stdClass
    {
        return match ($block->type ?? null) {
            'tool_call' => (object) ['type' => 'tool_use', 'id' => $block->id ?? '', 'name' => $block->name ?? '', 'input' => $block->input ?? new \stdClass()],
            'tool_result' => property_exists($block, 'call_id') ? (object) ['type' => 'tool_result', 'tool_use_id' => $block->call_id, 'content' => $block->content ?? '', 'is_error' => $block->is_error ?? false] : $block,
            'provider' => 'anthropic' === ($block->provider ?? null) && ($block->data ?? null) instanceof \stdClass ? $block->data : null,
            default => $block,
        };
    }

    /**
     * The messages and the pending calls of a conversation, as stored (JSON), converted.
     *
     * @return array{string, ?string}
     */
    public static function upConversation(string $messages, ?string $pending): array
    {
        return self::each($messages, $pending, self::upBlock(...));
    }

    /**
     * @return array{string, ?string}
     */
    public static function downConversation(string $messages, ?string $pending): array
    {
        return self::each($messages, $pending, self::downBlock(...));
    }

    /**
     * @param callable(\stdClass): ?\stdClass $block
     *
     * @return array{string, ?string}
     */
    private static function each(string $messages, ?string $pending, callable $block): array
    {
        $blocks = static fn (array $items): array => array_values(array_filter(array_map(
            static fn (mixed $item): mixed => $item instanceof \stdClass ? $block($item) : $item,
            $items,
        ), static fn (mixed $item): bool => null !== $item));
        $list = json_decode($messages, false, 512, \JSON_THROW_ON_ERROR);
        foreach (\is_array($list) ? $list : [] as $message) {
            if ($message instanceof \stdClass && \is_array($message->content ?? null)) {
                $message->content = $blocks($message->content);
            }
        }
        $calls = null === $pending ? null : json_decode($pending, false, 512, \JSON_THROW_ON_ERROR);

        return [
            json_encode($list, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
            \is_array($calls) ? json_encode($blocks($calls), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE) : null,
        ];
    }

    /**
     * @param callable(string, ?string): array{string, ?string} $conversion
     */
    private function convert(callable $conversion): void
    {
        // Every workspace's conversations: past the row-level security, for this transaction only.
        $this->connection->executeQuery("SELECT set_config('app.system', 'on', true)");
        foreach ($this->connection->fetchAllAssociative('SELECT id, messages, pending FROM core.assistant_conversation') as $row) {
            if (!\is_string($row['messages']) || !(null === $row['pending'] || \is_string($row['pending']))) {
                continue;
            }
            [$messages, $pending] = $conversion($row['messages'], $row['pending']);
            $this->addSql('UPDATE core.assistant_conversation SET messages = ?, pending = ? WHERE id = ?', [$messages, $pending, $row['id']]);
        }
    }
}
