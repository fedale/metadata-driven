<?php

declare(strict_types=1);

namespace App\Shared\Api;

/**
 * Port implemented by a module with endpoints of its own under /api/v1/, for the API's OpenAPI
 * document (docs/api.md, "OpenAPI").
 *
 * Implementations are tagged "app.openapi_paths" automatically (config/services.yaml).
 */
interface OpenApiPathsInterface
{
    /**
     * The paths, below /api/v1, with the operations this caller may do; none it may not.
     *
     * @return array<string, array<string, mixed>>
     */
    public function paths(ApiCaller $caller): array;

    /**
     * The schemas those paths refer to (#/components/schemas/<name>).
     *
     * @return array<string, array<string, mixed>>
     */
    public function schemas(ApiCaller $caller): array;
}
