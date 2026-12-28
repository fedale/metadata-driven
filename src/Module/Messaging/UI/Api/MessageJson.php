<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI\Api;

use App\Module\Messaging\Application\MessagingAccess;
use App\Module\Messaging\Application\References;
use App\Module\Messaging\Domain\Model\ChatMessage;
use App\Module\Messaging\Domain\Model\Conversation;
use App\Module\Messaging\Domain\Model\Person;
use App\Module\Messaging\Domain\Model\ReferenceTokens;
use App\Module\Messaging\Domain\Repository\ConversationRepository;
use App\Module\Messaging\UI\ConversationPage;
use Symfony\Component\HttpFoundation\UrlHelper;

/**
 * The conversations and the messages as the REST API gives them (docs/api.md, "Messages"), for
 * the member calling. Those it is given come from Conversations, which checked they are theirs.
 */
final readonly class MessageJson
{
    public function __construct(
        private ConversationRepository $repository,
        private MessagingAccess $access,
        private References $references,
        private ConversationPage $page,
        private UrlHelper $urls,
    ) {
    }

    /**
     * @param list<Person> $people its participants
     *
     * @return array<string, mixed>
     */
    public function conversation(Conversation $conversation, array $people): array
    {
        $me = $this->access->me();

        return [
            'id' => $conversation->id,
            'kind' => $conversation->kind->value,
            'title' => $this->page->title($conversation, $people),
            'participants' => array_map(static fn (Person $person): array => [
                'id' => $person->userId,
                'name' => $person->name,
                'me' => $me === $person->userId,
                'active' => $person->active,
            ], $people),
            'lastPosition' => $conversation->lastPosition,
            'lastReadPosition' => $conversation->lastReadPosition,
            'unread' => $conversation->unread(),
            'revision' => $conversation->revision,
            'lastMessageAt' => $conversation->lastMessageAt->format(\DATE_ATOM),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function message(ChatMessage $message): array
    {
        return $this->messages([$message])[0];
    }

    /**
     * @param list<ChatMessage> $messages
     *
     * @return list<array<string, mixed>>
     */
    public function messages(array $messages): array
    {
        $me = $this->access->me();
        $reactions = $this->repository->reactions(array_map(static fn (ChatMessage $message): string => $message->id, $messages));
        $userIds = array_filter(array_map(static fn (ChatMessage $message): ?string => $message->authorId, $messages));
        foreach ($reactions as $byEmoji) {
            foreach ($byEmoji as $reacting) {
                array_push($userIds, ...$reacting);
            }
        }
        $persons = $this->repository->persons(array_values($userIds));
        $names = $this->references->named(...array_map(static fn (ChatMessage $message): string => $message->body, $messages));

        $json = [];
        foreach ($messages as $message) {
            $given = [];
            foreach ($reactions[$message->id] ?? [] as $emoji => $reacting) {
                $given[] = [
                    'emoji' => $emoji,
                    'mine' => \in_array($me, $reacting, true),
                    'members' => array_map(static fn (string $id): array => self::member($id, $persons), $reacting),
                ];
            }
            $references = [];
            foreach (ReferenceTokens::in($message->body) as $kind => $ids) {
                foreach ($ids as $id) {
                    $token = \sprintf('@[%s:%s]', $kind, $id);
                    // Null for one not for this reader, and for one that is no more: the two are not told apart.
                    $reference = $names[$token] ?? null;
                    $references[] = [
                        'token' => $token,
                        'kind' => $kind,
                        'id' => $id,
                        'name' => $reference?->name,
                        'url' => null === $reference?->url ? null : $this->urls->getAbsoluteUrl($reference->url),
                    ];
                }
            }
            $json[] = [
                'id' => $message->id,
                'conversation' => $message->conversationId,
                'position' => $message->position,
                'revision' => $message->revision,
                'author' => null === $message->authorId ? null : self::member($message->authorId, $persons),
                'mine' => $me === $message->authorId,
                // The workflow that sent it in its author's name; null: they wrote it.
                'workflow' => $message->workflow,
                'body' => $message->body,
                'references' => $references,
                'replyTo' => $message->replyToId,
                'reactions' => $given,
                'createdAt' => $message->createdAt->format(\DATE_ATOM),
                'editedAt' => $message->editedAt?->format(\DATE_ATOM),
                'deleted' => $message->isDeleted(),
            ];
        }

        return $json;
    }

    /**
     * @param array<string, Person> $persons
     *
     * @return array{id: string, name: string|null}
     */
    private static function member(string $id, array $persons): array
    {
        return ['id' => $id, 'name' => $persons[$id]->name ?? null];
    }
}
