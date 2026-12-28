<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Api;

use App\Shared\Api\ApiCaller;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The workspace's model as the REST API's caller may see it (docs/api.md, "The model"): the
 * objects whose records it may read, and of each the fields it may read (a password, never
 * read, is listed as write-only).
 */
final class ObjectApiController extends AbstractController
{
    public const string OBJECT_REQUIREMENT = '[a-z][a-z0-9_]*';

    public function __construct(
        private readonly ObjectJson $objectJson,
        private readonly ReadableApiObject $objects,
        private readonly OpenApiDocument $openApi,
    ) {
    }

    /**
     * The API as OpenAPI 3.1, for this key: what its role may read and write (docs/api.md,
     * "OpenAPI").
     */
    #[Route('/api/v1/openapi.json', name: 'api_openapi', methods: ['GET'])]
    public function openApi(#[CurrentUser] ApiCaller $caller): JsonResponse
    {
        return $this->json($this->openApi->build($caller));
    }

    #[Route('/api/v1/objects', name: 'api_objects', methods: ['GET'])]
    public function index(): JsonResponse
    {
        return $this->json(['data' => array_map(ObjectJson::summary(...), $this->objectJson->readable())]);
    }

    #[Route('/api/v1/objects/{object}', name: 'api_object', requirements: ['object' => self::OBJECT_REQUIREMENT], methods: ['GET'])]
    public function show(string $object): JsonResponse
    {
        return $this->json($this->objectJson->describe($this->objects->get($object), $this->writes()));
    }

    /**
     * Whether the caller may write at all: a personal token of the read scope may not.
     */
    private function writes(): bool
    {
        $caller = $this->getUser();

        return !$caller instanceof ApiCaller || $caller->writes();
    }
}
