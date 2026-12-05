<?php

declare(strict_types=1);

namespace App\Module\Api\UI\Controller;

use App\Module\Api\Application\Security\ApiKeyUser;
use App\Shared\Workspace\CurrentWorkspace;
use App\Shared\Workspace\Workspaces;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Who the caller is: its key, the role it acts as, the workspace. What a client asks first, to
 * check its key.
 */
final class MeController extends AbstractController
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly Workspaces $workspaces,
    ) {
    }

    #[Route('/api/v1/me', name: 'api_me', methods: ['GET'])]
    public function __invoke(#[CurrentUser] ApiKeyUser $user): JsonResponse
    {
        $key = $user->key;
        $workspace = $this->workspaces->byId($this->current->id());

        return $this->json([
            'key' => [
                'id' => $key->id,
                'name' => $key->name,
                'prefix' => $key->prefix,
                'createdBy' => $key->createdBy,
                'createdAt' => $key->createdAt->format(\DATE_ATOM),
                'expiresAt' => $key->expiresAt?->format(\DATE_ATOM),
            ],
            'role' => $key->role,
            'workspace' => null === $workspace ? null : ['slug' => $workspace->slug, 'name' => $workspace->name],
        ]);
    }
}
