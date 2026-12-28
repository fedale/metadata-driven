<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI;

use App\Module\Messaging\Application\Conversations;
use App\Module\Messaging\Application\MessagingAccess;
use App\Module\Messaging\Domain\Model\ChatMessage;
use App\Module\Messaging\Domain\Model\Conversation;
use App\Module\Messaging\Domain\Model\ConversationSummary;
use App\Module\Messaging\Domain\Model\Person;
use App\Module\Messaging\Domain\Repository\ConversationRepository;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What the pages of the messages show, worked out for who reads them. The conversations it is given
 * come from Conversations, which checked they are theirs.
 *
 * @phpstan-type Line array{message: ChatMessage, author: Person|null, mine: bool, html: string, excerpt: string, reactions: list<array{emoji: string, mine: bool, names: list<string>}>, quote: array{author: Person|null, deleted: bool, excerpt: string, position: int, id: string}|null}
 */
final readonly class ConversationPage
{
    /** The messages of a page. */
    public const int MESSAGES = 50;

    public function __construct(
        private Conversations $conversations,
        private ConversationRepository $repository,
        private MessagingAccess $access,
        private MessageMarkdown $markdown,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @return list<array{id: string, title: string, person: Person|null, unread: int, at: \DateTimeImmutable, last: string|null}>
     */
    public function list(): array
    {
        $me = $this->access->me();

        return array_map(function (ConversationSummary $summary) use ($me): array {
            $last = $summary->lastMessage;

            return [
                'id' => $summary->conversation->id,
                'title' => $this->title($summary->conversation, $summary->people),
                'person' => $summary->conversation->isGroup() ? null : array_find($summary->people, static fn (Person $person): bool => $me !== $person->userId),
                'unread' => $summary->conversation->unread(),
                'at' => $summary->conversation->lastMessageAt,
                'last' => null === $last ? null : ($last->isDeleted() ? $this->translator->trans('messaging.deleted') : $this->markdown->excerpt($last->body, 80)),
            ];
        }, $this->conversations->all());
    }

    /**
     * A group's name, or the other member's.
     *
     * @param list<Person> $people
     */
    public function title(Conversation $conversation, array $people): string
    {
        $me = $this->access->me();

        return $conversation->name
            ?? array_find($people, static fn (Person $person): bool => $me !== $person->userId)->name
            ?? $this->translator->trans('messaging.deleted_account');
    }

    /**
     * A page of messages: the latest, unless it ends elsewhere.
     *
     * @return list<Line>
     */
    public function lines(Conversation $conversation, int $end): array
    {
        return $this->show($conversation, $this->repository->messages($conversation->id, max(1, $end - self::MESSAGES + 1), $end));
    }

    /**
     * @return list<Line> the messages sent or changed since a revision
     */
    public function changes(Conversation $conversation, int $revision): array
    {
        return $this->show($conversation, $this->repository->changedSince($conversation->id, $revision));
    }

    /**
     * @return list<Line> the message alone
     */
    public function line(Conversation $conversation, int $position): array
    {
        return $this->show($conversation, $this->repository->messages($conversation->id, $position, $position));
    }

    /**
     * @param list<ChatMessage> $messages
     *
     * @return list<Line>
     */
    private function show(Conversation $conversation, array $messages): array
    {
        $me = $this->access->me();
        $quoted = $this->repository->messagesById($conversation->id, array_values(array_filter(array_map(static fn (ChatMessage $message): ?string => $message->replyToId, $messages))));
        $reactions = $this->repository->reactions(array_map(static fn (ChatMessage $message): string => $message->id, $messages));
        $reacting = array_merge(...array_map(array_values(...), array_values($reactions)));
        $authors = $this->repository->persons([
            ...array_values(array_filter(array_map(static fn (ChatMessage $message): ?string => $message->authorId, [...$messages, ...array_values($quoted)]))),
            ...array_merge(...$reacting),
        ]);

        return array_map(function (ChatMessage $message) use ($me, $quoted, $reactions, $authors): array {
            $quote = $quoted[$message->replyToId ?? ''] ?? null;

            return [
                'message' => $message,
                'author' => $authors[$message->authorId ?? ''] ?? null,
                'mine' => $me === $message->authorId,
                'html' => $message->isDeleted() ? '' : $this->markdown->toHtml($message->body),
                'excerpt' => $message->isDeleted() ? '' : $this->markdown->excerpt($message->body),
                'reactions' => array_map(static fn (string $emoji, array $userIds): array => [
                    'emoji' => $emoji,
                    'mine' => \in_array($me, $userIds, true),
                    'names' => array_map(static fn (string $userId): string => $authors[$userId]->name ?? '', $userIds),
                ], array_keys($reactions[$message->id] ?? []), array_values($reactions[$message->id] ?? [])),
                'quote' => null === $quote || $message->isDeleted() ? null : [
                    'author' => $authors[$quote->authorId ?? ''] ?? null,
                    'deleted' => $quote->isDeleted(),
                    'excerpt' => $quote->isDeleted() ? '' : $this->markdown->excerpt($quote->body),
                    'position' => $quote->position,
                    'id' => $quote->id,
                ],
            ];
        }, $messages);
    }
}
