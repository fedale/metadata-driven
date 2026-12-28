<?php

declare(strict_types=1);

namespace App\Module\Messaging\UI\Api;

use App\Module\Messaging\Application\Conversations;
use App\Module\Messaging\Domain\Model\ChatMessage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * A message over the REST API (docs/api.md, "Messages"): edited and deleted by its author, reacted
 * to by any participant.
 */
#[Route('/api/v1/messages/{id}', name: 'api_message_', requirements: ['id' => Requirement::UUID])]
final class MessageApiController extends AbstractController
{
    public function __construct(
        private readonly Conversations $conversations,
        private readonly MessagingApi $api,
        private readonly MessageJson $messageJson,
    ) {
    }

    #[Route('', name: 'update', methods: ['PATCH'])]
    public function update(string $id, #[MapRequestPayload(acceptFormat: 'json')] MessageChange $change): JsonResponse
    {
        return $this->json($this->messageJson->message($this->api->run(fn (): ChatMessage => $this->conversations->edit($this->conversations->of($id), $id, $change->body))));
    }

    #[Route('', name: 'delete', methods: ['DELETE'])]
    public function delete(string $id): Response
    {
        $this->api->run(fn (): ChatMessage => $this->conversations->delete($this->conversations->of($id), $id));

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Adds one's reaction (PUT) or takes it back (DELETE): done already, nothing changes.
     */
    #[Route('/reactions/{emoji}', name: 'react', methods: ['PUT'])]
    #[Route('/reactions/{emoji}', name: 'unreact', methods: ['DELETE'])]
    public function react(string $id, string $emoji, string $_route): Response
    {
        $this->api->run(fn (): ChatMessage => $this->conversations->react($this->conversations->of($id), $id, $emoji, 'api_message_react' === $_route));

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
