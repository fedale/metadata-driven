<?php

declare(strict_types=1);

namespace App\Module\Api\UI\Controller;

use App\Module\Api\Application\Security\ApiAppUser;
use App\Module\Api\Application\Security\ApiKeyUser;
use App\Module\Api\Application\Security\ApiPortalUser;
use App\Module\Api\Application\Security\ApiTokenUser;
use App\Module\Api\Application\Security\ApiUser;
use App\Shared\Workspace\CurrentWorkspace;
use App\Shared\Workspace\Workspaces;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Who the caller is: its key, the role it acts as (or, for a personal token, the member and the
 * scope; for an application, the application, the member and the scopes), the workspace. What a
 * client asks first, to check its key.
 */
final class MeController extends AbstractController
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly Workspaces $workspaces,
    ) {
    }

    #[Route('/api/v1/me', name: 'api_me', methods: ['GET'])]
    public function __invoke(#[CurrentUser] ApiUser $user): JsonResponse
    {
        $workspace = $this->workspaces->byId($this->current->id());
        $workspace = null === $workspace ? null : ['slug' => $workspace->slug, 'name' => $workspace->name];
        if ($user instanceof ApiPortalUser) {
            $client = $user->access->client;
            $identity = $user->identity;

            // The record by its address: the application reads it through the records API, as
            // the person's portal roles let it (their own record needs a role giving it).
            return $this->json([
                'app' => [
                    'id' => $client->id,
                    'clientId' => $client->clientId,
                    'name' => $client->name,
                    'scopes' => $user->access->scopes,
                    'expiresAt' => $user->access->expiresAt->format(\DATE_ATOM),
                ],
                'portal' => [
                    'object' => $identity->object,
                    'identity' => ['id' => $identity->id, 'email' => $identity->email],
                    'record' => [
                        'id' => $identity->recordId,
                        'href' => $this->generateUrl('api_record_show', ['object' => $identity->object, 'id' => $identity->recordId]),
                    ],
                ],
                'role' => null,
                'member' => null,
                'workspace' => $workspace,
            ]);
        }
        if ($user instanceof ApiAppUser) {
            $client = $user->access->client;

            return $this->json([
                'app' => [
                    'id' => $client->id,
                    'clientId' => $client->clientId,
                    'name' => $client->name,
                    'scopes' => $user->access->scopes,
                    'expiresAt' => $user->access->expiresAt->format(\DATE_ATOM),
                ],
                'role' => null,
                'member' => $user->access->member,
                'workspace' => $workspace,
            ]);
        }
        \assert($user instanceof ApiKeyUser || $user instanceof ApiTokenUser);
        $key = $user->key;

        return $this->json([
            'key' => [
                'id' => $key->id,
                'name' => $key->name,
                'prefix' => $key->prefix,
                'createdBy' => $key->createdBy,
                'createdAt' => $key->createdAt->format(\DATE_ATOM),
                'expiresAt' => $key->expiresAt?->format(\DATE_ATOM),
                'personal' => $key->isPersonal(),
                'scope' => $key->scope->value,
                'messages' => $key->messages,
            ],
            'role' => $key->role,
            'member' => $key->owner,
            'workspace' => $workspace,
        ]);
    }
}
