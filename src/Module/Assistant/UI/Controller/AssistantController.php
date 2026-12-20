<?php

declare(strict_types=1);

namespace App\Module\Assistant\UI\Controller;

use App\Module\Assistant\Application\AssistantLoop;
use App\Module\Assistant\Application\Conversations;
use App\Module\Assistant\Domain\Conversation;
use App\Module\Assistant\Domain\ConversationSummary;
use App\Module\Assistant\UI\AssistantAccess;
use App\Module\Assistant\UI\AssistantMarkdown;
use App\Module\Assistant\UI\ConversationView;
use App\Module\Assistant\UI\Request\AssistantDecision;
use App\Module\Assistant\UI\Request\AssistantMessage;
use App\Module\Assistant\UI\ServerSentEvents;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\EventStreamResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The assistant's panel (docs/assistant.md, assistant_controller.js): the member's conversations
 * as JSON, and each message or decision answered as a stream of server-sent events while the
 * loop runs. Every request is the member's, in the pages' session: their conversations only, and
 * a token of the panel (X-CSRF-Token) on every change.
 */
#[Route('/assistant', name: 'assistant_')]
final class AssistantController extends AbstractController
{
    public const string CSRF = 'assistant';

    private const string ID = '[0-9a-f-]{36}';

    public function __construct(
        private readonly AssistantAccess $access,
        private readonly Conversations $conversations,
        private readonly AssistantLoop $loop,
        private readonly ConversationView $view,
        private readonly AssistantMarkdown $markdown,
    ) {
    }

    #[Route('/conversations', name: 'conversations', methods: ['GET'])]
    public function index(): JsonResponse
    {
        $this->denyUnlessAvailable();

        return $this->json(['conversations' => array_map(static fn (ConversationSummary $conversation): array => [
            'id' => $conversation->id,
            'title' => $conversation->title,
            'updated' => $conversation->updatedAt->format(\DATE_ATOM),
        ], $this->conversations->owned($this->access->owner()))]);
    }

    #[Route('/conversations/{id}', name: 'conversation', requirements: ['id' => self::ID], methods: ['GET'])]
    public function show(string $id, Request $request): JsonResponse
    {
        $this->denyUnlessAvailable();

        return $this->json($this->view->of($this->conversation($id), $request->getHost()));
    }

    #[Route('/conversations', name: 'start', methods: ['POST'])]
    public function start(Request $request, #[MapRequestPayload] AssistantMessage $message): Response
    {
        $this->denyUnlessAllowed($request);
        $conversation = $this->conversations->start($this->access->owner(), trim($message->text));

        return $this->streamRun($request, $conversation, function (ServerSentEvents $events) use ($conversation, $message, $request): void {
            $events->send('conversation', ['id' => $conversation->id, 'title' => $conversation->title]);
            $this->loop->say($conversation, trim($message->text), $request->getLocale(), $events);
        });
    }

    #[Route('/conversations/{id}/messages', name: 'say', requirements: ['id' => self::ID], methods: ['POST'])]
    public function say(string $id, Request $request, #[MapRequestPayload] AssistantMessage $message): Response
    {
        $this->denyUnlessAllowed($request);
        $conversation = $this->conversation($id);

        return $this->streamRun($request, $conversation, fn (ServerSentEvents $events) => $this->loop->say($conversation, trim($message->text), $request->getLocale(), $events));
    }

    #[Route('/conversations/{id}/decision', name: 'decide', requirements: ['id' => self::ID], methods: ['POST'])]
    public function decide(string $id, Request $request, #[MapRequestPayload] AssistantDecision $decision): Response
    {
        $this->denyUnlessAllowed($request);
        $conversation = $this->conversation($id);
        if (null === $conversation->pending) {
            return $this->json(['error' => 'Nothing waits for a decision in this conversation.'], Response::HTTP_CONFLICT);
        }

        return $this->streamRun($request, $conversation, fn (ServerSentEvents $events) => $this->loop->decide($conversation, $decision->allowed, $request->getLocale(), $events));
    }

    #[Route('/conversations/{id}', name: 'delete', requirements: ['id' => self::ID], methods: ['DELETE'])]
    public function delete(string $id, Request $request): Response
    {
        $this->denyUnlessAllowed($request);
        if (!$this->conversations->delete($this->access->owner(), $id)) {
            throw $this->createNotFoundException('No such conversation.');
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    /**
     * The loop's run as server-sent events, the conversation locked meanwhile; the session saved
     * first, so that the member's other pages are not kept waiting on it.
     *
     * @param callable(ServerSentEvents): void $run
     */
    private function streamRun(Request $request, Conversation $conversation, callable $run): Response
    {
        $lock = $this->conversations->lock($conversation);
        if (null === $lock) {
            return $this->json(['error' => 'The assistant is already answering in this conversation.'], Response::HTTP_CONFLICT);
        }
        if ($request->hasSession()) {
            $request->getSession()->save();
        }

        $host = $request->getHost();

        return new EventStreamResponse(function (EventStreamResponse $response) use ($run, $lock, $conversation, $host): void {
            try {
                $events = new ServerSentEvents($response, $this->markdown, $host);
                $run($events);
                $events->send('done', ['id' => $conversation->id, 'title' => $conversation->title, 'waiting' => null !== $conversation->pending]);
            } finally {
                $lock->release();
            }
        });
    }

    private function conversation(string $id): Conversation
    {
        return $this->conversations->find($this->access->owner(), $id) ?? throw $this->createNotFoundException('No such conversation.');
    }

    private function denyUnlessAvailable(): void
    {
        if (!$this->access->offered()) {
            throw $this->createNotFoundException('The assistant is off.');
        }
        if (!$this->access->available()) {
            throw $this->createAccessDeniedException('No permission to use the assistant.');
        }
    }

    private function denyUnlessAllowed(Request $request): void
    {
        $this->denyUnlessAvailable();
        if (!$this->isCsrfTokenValid(self::CSRF, (string) $request->headers->get('X-CSRF-Token'))) {
            throw $this->createAccessDeniedException('The panel\'s token is missing or expired: reload the page.');
        }
    }
}
