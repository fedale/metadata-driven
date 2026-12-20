<?php

declare(strict_types=1);

namespace App\Module\Api\Infrastructure\Security;

use App\Module\Api\Application\Http\ApiProblem;
use App\Module\Api\Application\OAuth\OAuthChallenge;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * The api firewall's 401s, as problem details: no key (its entry point), a key refused (its
 * failure handler). Never a redirect to the sign-in page. While the workspace's applications are
 * on, the challenge says where the protected resource metadata are (OAuthChallenge).
 */
final readonly class ApiAuthenticationResponses implements AuthenticationEntryPointInterface, AuthenticationFailureHandlerInterface
{
    public function __construct(
        private OAuthChallenge $challenge,
    ) {
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return self::unauthorized('An API key is required: "Authorization: Bearer md_…".', $this->challenge->header($request));
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return self::unauthorized(strtr($exception->getMessageKey(), $exception->getMessageData()), $this->challenge->header($request, 'invalid_token'));
    }

    private static function unauthorized(string $detail, string $challenge): Response
    {
        return ApiProblem::response(Response::HTTP_UNAUTHORIZED, $detail, headers: ['WWW-Authenticate' => $challenge]);
    }
}
