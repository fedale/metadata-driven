<?php

declare(strict_types=1);

namespace App\Module\Api\Application\Http;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * An /api/ error as RFC 9457 problem details, application/problem+json: its status, a title (the
 * status's reason phrase), a detail for the client, and members of its own (a field's errors).
 */
final class ApiProblem
{
    public const string CONTENT_TYPE = 'application/problem+json';

    /**
     * @param array<string, mixed>  $extra   members besides type, title, status and detail
     * @param array<string, string> $headers
     */
    public static function response(int $status, ?string $detail = null, array $extra = [], array $headers = []): JsonResponse
    {
        $body = ['type' => 'about:blank', 'title' => Response::$statusTexts[$status] ?? 'Error', 'status' => $status];
        if (null !== $detail && '' !== $detail) {
            $body['detail'] = $detail;
        }

        return new JsonResponse($body + $extra, $status, ['Content-Type' => self::CONTENT_TYPE] + $headers);
    }
}
