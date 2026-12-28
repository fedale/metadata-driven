<?php

declare(strict_types=1);

namespace App\Module\Messaging\Infrastructure\Dbal;

use App\Module\Messaging\Domain\Model\ChatMessage;
use App\Module\Messaging\Domain\Model\Conversation;
use App\Module\Messaging\Domain\Model\ConversationKind;
use App\Module\Messaging\Domain\Model\ConversationSummary;
use App\Module\Messaging\Domain\Model\Person;
use App\Module\Messaging\Domain\Repository\ConversationRepository;
use App\Shared\Database\WorkspaceScope;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Uid\Uuid;

/**
 * core.conversation, core.conversation_participant, core.message and core.message_reaction. Row-level security keeps every
 * query in the current workspace. The members are named by their account's id: a change of email
 * changes nothing here, and the database takes a deleted account out.
 */
#[AsAlias(ConversationRepository::class)]
final readonly class DbalConversationRepository implements ConversationRepository
{
    /** The conversations of a member, :user. */
    private const string MINE = 'core.conversation c JOIN core.conversation_participant p ON p.conversation_id = c.id AND p.user_id = :user WHERE c.workspace_id = '.WorkspaceScope::CURRENT;

    private const string CONVERSATION = 'c.id, c.kind, c.name, c.last_position, c.revision, c.last_message_at, p.last_read_position';

    private const string PERSON = <<<'SQL'
        u.id AS user_id, u.email, p.photo, trim(concat(p.first_name, ' ', p.last_name)) AS name,
        u.is_active AND EXISTS (SELECT 1 FROM core.workspace_membership w WHERE w.user_id = u.id AND w.workspace_id =
        SQL.' '.WorkspaceScope::CURRENT.') AS active FROM core.app_user u LEFT JOIN core.app_user_profile p ON p.user_id = u.id';

    /** With the microseconds, which order what happens within a second. */
    private const string EXACT_TIME = 'Y-m-d H:i:s.u';
    private const string TIME = 'Y-m-d H:i:s';

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function ofMember(string $userId, int $limit): array
    {
        $conversations = array_map(self::conversation(...), $this->connection->fetchAllAssociative(
            \sprintf('SELECT %s FROM %s ORDER BY c.last_message_at DESC, c.id DESC LIMIT %d', self::CONVERSATION, self::MINE, max(1, $limit)),
            ['user' => $userId],
        ));
        if ([] === $conversations) {
            return [];
        }
        $ids = array_map(static fn (Conversation $conversation): string => $conversation->id, $conversations);
        $last = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT m.* FROM core.message m JOIN core.conversation c ON c.id = m.conversation_id AND c.last_position = m.position WHERE c.id IN (?)',
            [$ids],
            [ArrayParameterType::STRING],
        ) as $row) {
            $message = self::toMessage($row);
            $last[$message->conversationId] = $message;
        }
        $people = $this->peopleOf($ids);

        return array_map(static fn (Conversation $conversation): ConversationSummary => new ConversationSummary(
            $conversation,
            $last[$conversation->id] ?? null,
            $people[$conversation->id] ?? [],
        ), $conversations);
    }

    public function groupsOf(string $userId): array
    {
        $groups = [];
        foreach ($this->connection->fetchAllAssociative('SELECT c.id, c.name FROM '.self::MINE.' AND c.kind = :kind ORDER BY c.last_message_at DESC, c.id DESC', ['user' => $userId, 'kind' => ConversationKind::Group->value]) as $row) {
            $groups[self::text($row['id'])] = self::text($row['name']);
        }

        return $groups;
    }

    public function conversationOf(string $userId, string $messageId): ?string
    {
        $id = $this->connection->fetchOne('SELECT c.id FROM '.self::MINE.' AND EXISTS (SELECT 1 FROM core.message m WHERE m.conversation_id = c.id AND m.id = :message)', ['user' => $userId, 'message' => $messageId]);

        return \is_string($id) ? $id : null;
    }

    public function find(string $userId, string $id): ?Conversation
    {
        return $this->one($userId, $id, '');
    }

    public function lock(string $userId, string $id): ?Conversation
    {
        return $this->one($userId, $id, ' FOR UPDATE OF c');
    }

    public function direct(string $userId, string $otherId): string
    {
        $key = [$userId, $otherId];
        sort($key);
        $key = implode(':', $key);
        $id = Uuid::v7()->toRfc4122();
        $now = new \DateTimeImmutable()->format(self::EXACT_TIME);
        // Someone making it at this moment is waited for: theirs is then found below.
        $made = $this->connection->executeStatement(
            \sprintf('INSERT INTO core.conversation (id, workspace_id, kind, direct_key, created_at, last_message_at) VALUES (?, %s, ?, ?, ?, ?) ON CONFLICT (workspace_id, direct_key) DO NOTHING', WorkspaceScope::CURRENT),
            [$id, ConversationKind::Direct->value, $key, $now, $now],
        );
        if (0 === $made) {
            return self::text($this->connection->fetchOne(\sprintf('SELECT id FROM core.conversation WHERE workspace_id = %s AND direct_key = ?', WorkspaceScope::CURRENT), [$key]));
        }
        $this->join($id, [$userId, $otherId], 0);

        return $id;
    }

    public function addGroup(string $name, array $userIds): string
    {
        $id = Uuid::v7()->toRfc4122();
        $now = new \DateTimeImmutable()->format(self::EXACT_TIME);
        $this->connection->insert('core.conversation', ['id' => $id, 'kind' => ConversationKind::Group->value, 'name' => $name, 'created_at' => $now, 'last_message_at' => $now]);
        $this->join($id, $userIds, 0);

        return $id;
    }

    public function rename(string $id, string $name): void
    {
        $this->connection->update('core.conversation', ['name' => $name], ['id' => $id]);
    }

    public function people(string $id): array
    {
        return $this->peopleOf([$id])[$id] ?? [];
    }

    public function persons(array $userIds): array
    {
        if ([] === $userIds) {
            return [];
        }
        $persons = [];
        foreach ($this->connection->fetchAllAssociative('SELECT '.self::PERSON.' WHERE u.id IN (?)', [array_values(array_unique($userIds))], [ArrayParameterType::STRING]) as $row) {
            $person = self::person($row);
            $persons[$person->userId] = $person;
        }

        return $persons;
    }

    public function join(string $id, array $userIds, int $lastReadPosition): void
    {
        $now = new \DateTimeImmutable();
        foreach ($userIds as $i => $userId) {
            // A microsecond apart: their order is the one they were given in.
            $this->connection->executeStatement(
                \sprintf('INSERT INTO core.conversation_participant (conversation_id, user_id, workspace_id, joined_at, last_read_position) VALUES (?, ?, %s, ?, ?) ON CONFLICT DO NOTHING', WorkspaceScope::CURRENT),
                [$id, $userId, $now->modify(\sprintf('+%d microseconds', $i))->format(self::EXACT_TIME), $lastReadPosition],
            );
        }
    }

    public function leave(string $id, string $userId): void
    {
        $this->connection->delete('core.conversation_participant', ['conversation_id' => $id, 'user_id' => $userId]);
        $this->connection->executeStatement('DELETE FROM core.conversation c WHERE c.id = ? AND NOT EXISTS (SELECT 1 FROM core.conversation_participant p WHERE p.conversation_id = c.id)', [$id]);
    }

    public function addMessage(ChatMessage $message): void
    {
        $this->connection->insert('core.message', [
            'id' => $message->id,
            'conversation_id' => $message->conversationId,
            'author_id' => $message->authorId,
            'position' => $message->position,
            'revision' => $message->revision,
            'reply_to_id' => $message->replyToId,
            'body' => $message->body,
            'workflow' => $message->workflow,
            'created_at' => $message->createdAt->format(self::TIME),
        ]);
        $this->connection->update('core.conversation', [
            'last_position' => $message->position,
            'revision' => $message->revision,
            'last_message_at' => $message->createdAt->format(self::EXACT_TIME),
        ], ['id' => $message->conversationId]);
    }

    public function changeMessage(ChatMessage $message): void
    {
        $this->connection->update('core.message', [
            'body' => $message->body,
            'edited_at' => $message->editedAt?->format(self::TIME),
            'deleted_at' => $message->deletedAt?->format(self::TIME),
        ], ['id' => $message->id]);
        if ($message->isDeleted()) {
            $this->connection->delete('core.message_reaction', ['message_id' => $message->id]);
        }
        $this->connection->executeStatement('UPDATE core.message SET revision = :revision WHERE id = :id OR reply_to_id = :id', ['revision' => $message->revision, 'id' => $message->id]);
        $this->connection->update('core.conversation', ['revision' => $message->revision], ['id' => $message->conversationId]);
    }

    public function react(string $messageId, string $userId, string $emoji, bool $on): bool
    {
        return 0 < $this->connection->executeStatement(...($on
            ? [\sprintf('INSERT INTO core.message_reaction (message_id, user_id, emoji, workspace_id, created_at) VALUES (?, ?, ?, %s, ?) ON CONFLICT DO NOTHING', WorkspaceScope::CURRENT), [$messageId, $userId, $emoji, new \DateTimeImmutable()->format(self::EXACT_TIME)]]
            : ['DELETE FROM core.message_reaction WHERE message_id = ? AND user_id = ? AND emoji = ?', [$messageId, $userId, $emoji]]));
    }

    public function touch(ChatMessage $message, int $revision): void
    {
        $this->connection->update('core.message', ['revision' => $revision], ['id' => $message->id]);
        $this->connection->update('core.conversation', ['revision' => $revision], ['id' => $message->conversationId]);
    }

    public function reactions(array $messageIds): array
    {
        if ([] === $messageIds) {
            return [];
        }
        $reactions = [];
        foreach ($this->connection->fetchAllAssociative('SELECT message_id, emoji, user_id FROM core.message_reaction WHERE message_id IN (?) ORDER BY created_at', [$messageIds], [ArrayParameterType::STRING]) as $row) {
            $reactions[self::text($row['message_id'])][self::text($row['emoji'])][] = self::text($row['user_id']);
        }

        return $reactions;
    }

    public function message(string $conversationId, string $id): ?ChatMessage
    {
        return array_values($this->messagesById($conversationId, [$id]))[0] ?? null;
    }

    public function messagesById(string $conversationId, array $ids): array
    {
        $ids = array_values(array_filter(array_unique($ids), Uuid::isValid(...)));
        if ([] === $ids) {
            return [];
        }
        $messages = [];
        foreach ($this->connection->fetchAllAssociative('SELECT * FROM core.message WHERE conversation_id = ? AND id IN (?)', [$conversationId, $ids], [1 => ArrayParameterType::STRING]) as $row) {
            $message = self::toMessage($row);
            $messages[$message->id] = $message;
        }

        return $messages;
    }

    public function messages(string $conversationId, int $from, int $to): array
    {
        return array_map(self::toMessage(...), $this->connection->fetchAllAssociative(
            'SELECT * FROM core.message WHERE conversation_id = ? AND position BETWEEN ? AND ? ORDER BY position',
            [$conversationId, $from, $to],
        ));
    }

    public function changedSince(string $conversationId, int $revision, ?int $limit = null): array
    {
        return array_map(self::toMessage(...), $this->connection->fetchAllAssociative(
            'SELECT * FROM core.message WHERE conversation_id = ? AND revision > ? ORDER BY '.(null === $limit ? 'position' : \sprintf('revision FETCH FIRST %d ROWS WITH TIES', max(1, $limit))),
            [$conversationId, $revision],
        ));
    }

    public function markRead(string $conversationId, string $userId, int $position): void
    {
        $this->connection->executeStatement(
            'UPDATE core.conversation_participant SET last_read_position = :position WHERE conversation_id = :id AND user_id = :user AND last_read_position < :position',
            ['position' => $position, 'id' => $conversationId, 'user' => $userId],
        );
    }

    public function unreadCount(string $userId): int
    {
        return self::int($this->connection->fetchOne('SELECT COALESCE(SUM(GREATEST(0, c.last_position - p.last_read_position)), 0) FROM '.self::MINE, ['user' => $userId]));
    }

    public function takeUntold(string $conversationId, int $position): array
    {
        return array_map(self::text(...), $this->connection->fetchFirstColumn(
            'UPDATE core.conversation_participant SET notified_position = :position WHERE conversation_id = :id AND last_read_position < :position AND notified_position <= last_read_position RETURNING user_id',
            ['position' => $position, 'id' => $conversationId],
        ));
    }

    public function takeMentioned(string $conversationId, int $position, array $userIds): array
    {
        return array_map(self::text(...), $this->connection->fetchFirstColumn(
            'UPDATE core.conversation_participant SET notified_position = :position WHERE conversation_id = :id AND user_id IN (:users) AND last_read_position < :position AND notified_position < :position RETURNING user_id',
            ['position' => $position, 'id' => $conversationId, 'users' => $userIds],
            ['users' => ArrayParameterType::STRING],
        ));
    }

    public function deleteAloneIn(string $userId): void
    {
        $this->connection->executeStatement(<<<'SQL'
            DELETE FROM core.conversation c
            WHERE EXISTS (SELECT 1 FROM core.conversation_participant p WHERE p.conversation_id = c.id AND p.user_id = :user)
              AND NOT EXISTS (SELECT 1 FROM core.conversation_participant p WHERE p.conversation_id = c.id AND p.user_id <> :user)
            SQL, ['user' => $userId]);
    }

    private function one(string $userId, string $id, string $lock): ?Conversation
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        $row = $this->connection->fetchAssociative(\sprintf('SELECT %s FROM %s AND c.id = :id%s', self::CONVERSATION, self::MINE, $lock), ['user' => $userId, 'id' => $id]);

        return false === $row ? null : self::conversation($row);
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, list<Person>> conversation id => its participants, from the longest standing
     */
    private function peopleOf(array $ids): array
    {
        $people = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT cp.conversation_id, '.self::PERSON.' JOIN core.conversation_participant cp ON cp.user_id = u.id WHERE cp.conversation_id IN (?) ORDER BY cp.joined_at, u.id',
            [$ids],
            [ArrayParameterType::STRING],
        ) as $row) {
            $people[self::text($row['conversation_id'])][] = self::person($row);
        }

        return $people;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function conversation(array $row): Conversation
    {
        return new Conversation(
            self::text($row['id']),
            ConversationKind::from(self::text($row['kind'])),
            null === $row['name'] ? null : self::text($row['name']),
            self::int($row['last_position']),
            self::int($row['revision']),
            new \DateTimeImmutable(self::text($row['last_message_at'])),
            self::int($row['last_read_position']),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function toMessage(array $row): ChatMessage
    {
        return new ChatMessage(
            self::text($row['id']),
            self::text($row['conversation_id']),
            null === $row['author_id'] ? null : self::text($row['author_id']),
            self::int($row['position']),
            self::int($row['revision']),
            null === $row['reply_to_id'] ? null : self::text($row['reply_to_id']),
            self::text($row['body']),
            new \DateTimeImmutable(self::text($row['created_at'])),
            null === $row['edited_at'] ? null : new \DateTimeImmutable(self::text($row['edited_at'])),
            null === $row['deleted_at'] ? null : new \DateTimeImmutable(self::text($row['deleted_at'])),
            null === $row['workflow'] ? null : self::text($row['workflow']),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function person(array $row): Person
    {
        $email = self::text($row['email']);
        $name = self::text($row['name']);

        return new Person(self::text($row['user_id']), $email, '' === $name ? $email : $name, null === $row['photo'] ? null : self::text($row['photo']), true === $row['active']);
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }
}
