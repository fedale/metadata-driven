<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI\Api;

use App\Module\Messaging\Application\Conversations;
use App\Module\Messaging\Application\MessagingAccess;
use App\Module\Messaging\Domain\Model\ChatMessage;
use App\Module\Messaging\Domain\Model\Conversation;
use App\Module\Messaging\Domain\Model\ConversationSummary;
use App\Module\Messaging\Domain\Repository\ConversationRepository;
use App\Module\User\Contract\Dto\Member;
use App\Shared\Api\ApiProblemException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Uid\Uuid;

/**
 * The conversations over the REST API (docs/api.md, "Messages"), as the member the token or the
 * application acts for: through Conversations, as the pages. Who may call at all is checked
 * before, by path (ApiTokenScope), and by MessagingAccess.
 */
#[Route('/api/v1/conversations', name: 'api_conversation_', requirements: ['id' => Requirement::UUID, 'user' => Requirement::UUID])]
final class ConversationApiController extends AbstractController
{
    public function __construct(
        private readonly Conversations $conversations,
        private readonly ConversationRepository $repository,
        private readonly MessagingAccess $access,
        private readonly MessagingApi $api,
        private readonly MessageJson $messageJson,
    ) {
    }

    /**
     * The latest first, each with its last message.
     */
    #[Route('', name: 'list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $summaries = $this->conversations->all();
        $last = array_values(array_filter(array_map(static fn (ConversationSummary $summary): ?ChatMessage => $summary->lastMessage, $summaries)));
        $messages = array_column($this->messageJson->messages($last), null, 'conversation');

        return $this->json([
            'data' => array_map(fn (ConversationSummary $summary): array => $this->messageJson->conversation($summary->conversation, $summary->people) + ['lastMessage' => $messages[$summary->conversation->id] ?? null], $summaries),
            'meta' => ['unread' => $this->conversations->unreadCount()],
        ]);
    }

    /**
     * Whom one may write to.
     */
    #[Route('/members', name: 'members', methods: ['GET'])]
    public function members(): JsonResponse
    {
        $others = $this->access->others();

        return $this->json(['data' => array_map(static fn (string $id, Member $member): array => ['id' => $id, 'name' => $member->displayName], array_keys($others), array_values($others))]);
    }

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(#[MapRequestPayload(acceptFormat: 'json')] NewConversation $new): JsonResponse
    {
        $id = $this->api->run(fn (): string => $this->conversations->start($this->api->members($new->to), $new->name, $new->body));

        return $this->json($this->one($this->conversations->get($id)), Response::HTTP_CREATED, ['Location' => $this->generateUrl('api_conversation_show', ['id' => $id], UrlGeneratorInterface::ABSOLUTE_URL)]);
    }

    #[Route('/{id}', name: 'show', methods: ['GET'])]
    public function show(string $id): JsonResponse
    {
        return $this->json($this->one($this->get($id)));
    }

    /**
     * Renames a group.
     */
    #[Route('/{id}', name: 'update', methods: ['PATCH'])]
    public function update(string $id, #[MapRequestPayload(acceptFormat: 'json')] ConversationChange $change): JsonResponse
    {
        $this->api->run(fn () => $this->conversations->rename($id, $change->name));

        return $this->json($this->one($this->get($id)));
    }

    #[Route('/{id}/participants', name: 'participants_add', methods: ['POST'])]
    public function add(string $id, #[MapRequestPayload(acceptFormat: 'json')] NewParticipants $new): JsonResponse
    {
        // Not theirs is a 404, whatever the body says.
        $this->get($id);
        $this->api->run(fn () => $this->conversations->add($id, $this->api->members($new->members)));

        return $this->json($this->one($this->get($id)));
    }

    /**
     * Takes someone out of a group, or oneself.
     */
    #[Route('/{id}/participants/{user}', name: 'participants_remove', methods: ['DELETE'])]
    public function remove(string $id, string $user): Response
    {
        $user = strtolower($user);
        $this->api->run(fn () => $user === $this->access->me() ? $this->conversations->leave($id) : $this->conversations->remove($id, $user));

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * A page of messages, the oldest first, from the latest page back; or what changed since a
     * revision, by revision. Reading them here marks nothing read.
     */
    #[Route('/{id}/messages', name: 'messages', methods: ['GET'])]
    public function messages(string $id, #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] MessageListQuery $query = new MessageListQuery()): JsonResponse
    {
        $conversation = $this->get($id);
        if (null !== $query->since) {
            $messages = $this->repository->changedSince($id, $query->since, $query->limit);

            return $this->json([
                'data' => $this->messageJson->messages($messages),
                // Where to go on from: every change up to it was given.
                'meta' => ['revision' => [] === $messages ? $query->since : $messages[\count($messages) - 1]->revision],
            ]);
        }
        $end = min($conversation->lastPosition, null === $query->before ? $conversation->lastPosition : $query->before - 1);
        $from = max(1, $end - $query->limit + 1);

        return $this->json([
            'data' => $this->messageJson->messages($end < 1 ? [] : $this->repository->messages($id, $from, $end)),
            'meta' => ['revision' => $conversation->revision, 'next' => $end >= 1 && $from > 1 ? $from : null],
        ]);
    }

    #[Route('/{id}/messages', name: 'send', methods: ['POST'])]
    public function send(string $id, #[MapRequestPayload(acceptFormat: 'json')] NewMessage $new): JsonResponse
    {
        $conversation = $this->get($id);
        if (null !== $new->replyTo && (!Uuid::isValid($new->replyTo) || null === $this->conversations->message($conversation, $new->replyTo))) {
            throw new ApiProblemException(Response::HTTP_UNPROCESSABLE_ENTITY, '"replyTo" is no message of this conversation, or one deleted.');
        }
        $message = $this->api->run(fn (): ChatMessage => $this->conversations->send($id, $new->body, $new->replyTo));

        return $this->json($this->messageJson->message($message), Response::HTTP_CREATED);
    }

    /**
     * Marks read up to a position, never back.
     */
    #[Route('/{id}/read', name: 'read', methods: ['POST'])]
    public function read(string $id, #[MapRequestPayload(acceptFormat: 'json')] ReadUpTo $read): Response
    {
        $this->conversations->read($this->get($id), $read->position);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    private function get(string $id): Conversation
    {
        return $this->api->run(fn (): Conversation => $this->conversations->get($id));
    }

    /**
     * @return array<string, mixed>
     */
    private function one(Conversation $conversation): array
    {
        $people = $this->conversations->people($conversation);

        // Who may rename a group and take others out of it.
        return $this->messageJson->conversation($conversation, $people) + ['manager' => $this->conversations->manager($conversation, $people)?->userId];
    }
}
