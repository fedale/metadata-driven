<?php

declare(strict_types=1);

namespace App\Module\Assistant\Infrastructure\Dbal;

use App\Module\Assistant\Domain\ApiJson;
use App\Module\Assistant\Domain\Conversation;
use App\Module\Assistant\Domain\ConversationStore;
use App\Module\Assistant\Domain\ConversationSummary;
use App\Shared\Database\WorkspaceScope;
use Doctrine\DBAL\Connection;

/**
 * core.assistant_conversation: the current workspace's rows (its id set by the trigger on insert).
 * The messages kept as JSON exactly as the API gave them (ApiJson keeps an empty object one).
 */
final readonly class DbalConversationStore implements ConversationStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s';

    private const string COLUMNS = 'id, owner, title, messages, pending, created_at, updated_at';

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function owned(string $owner): array
    {
        $rows = $this->connection->fetchAllAssociative(
            \sprintf('SELECT id, title, updated_at FROM core.assistant_conversation WHERE workspace_id = %s AND owner = ? ORDER BY updated_at DESC, id', WorkspaceScope::CURRENT),
            [$owner],
        );

        return array_map(static fn (array $row): ConversationSummary => new ConversationSummary(
            self::text($row['id']),
            self::text($row['title']),
            new \DateTimeImmutable(self::text($row['updated_at'])),
        ), $rows);
    }

    public function find(string $owner, string $id): ?Conversation
    {
        $row = $this->connection->fetchAssociative(
            \sprintf('SELECT %s FROM core.assistant_conversation WHERE workspace_id = %s AND owner = ? AND id = ?', self::COLUMNS, WorkspaceScope::CURRENT),
            [$owner, $id],
        );

        return false === $row ? null : self::conversation($row);
    }

    public function save(Conversation $conversation): void
    {
        $messages = self::json($conversation->messages);
        $pending = null === $conversation->pending ? null : self::json($conversation->pending);
        $updated = $this->connection->executeStatement(
            \sprintf('UPDATE core.assistant_conversation SET title = ?, messages = ?, pending = ?, updated_at = ? WHERE workspace_id = %s AND id = ?', WorkspaceScope::CURRENT),
            [$conversation->title, $messages, $pending, $conversation->updatedAt->format(self::TIME_FORMAT), $conversation->id],
        );
        if (0 === $updated) {
            $this->connection->insert('core.assistant_conversation', [
                'id' => $conversation->id,
                'owner' => $conversation->owner,
                'title' => $conversation->title,
                'messages' => $messages,
                'pending' => $pending,
                'created_at' => $conversation->createdAt->format(self::TIME_FORMAT),
                'updated_at' => $conversation->updatedAt->format(self::TIME_FORMAT),
            ]);
        }
    }

    public function delete(string $owner, string $id): bool
    {
        return 0 < $this->connection->executeStatement(
            \sprintf('DELETE FROM core.assistant_conversation WHERE workspace_id = %s AND owner = ? AND id = ?', WorkspaceScope::CURRENT),
            [$owner, $id],
        );
    }

    public function keepLatest(string $owner, int $keep): void
    {
        $this->connection->executeStatement(
            \sprintf('DELETE FROM core.assistant_conversation WHERE workspace_id = %1$s AND owner = ? AND id NOT IN (
                SELECT id FROM core.assistant_conversation WHERE workspace_id = %1$s AND owner = ? ORDER BY updated_at DESC, id LIMIT ?)', WorkspaceScope::CURRENT),
            [$owner, $owner, max(0, $keep)],
        );
    }

    public function forget(string $owner): void
    {
        $this->connection->executeStatement(
            \sprintf('DELETE FROM core.assistant_conversation WHERE workspace_id = %s AND owner = ?', WorkspaceScope::CURRENT),
            [$owner],
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function conversation(array $row): Conversation
    {
        return new Conversation(
            self::text($row['id']),
            self::text($row['owner']),
            self::text($row['title']),
            self::list($row['messages']) ?? [],
            self::list($row['pending']),
            new \DateTimeImmutable(self::text($row['created_at'])),
            new \DateTimeImmutable(self::text($row['updated_at'])),
        );
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    private static function list(mixed $json): ?array
    {
        return \is_string($json) ? ApiJson::objects(ApiJson::decode($json)) : null;
    }

    /**
     * @param array<mixed> $value
     */
    private static function json(array $value): string
    {
        return ApiJson::encode($value);
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
