<?php

declare(strict_types=1);

namespace App\Module\Api\Application\OAuth;

use App\Module\Api\Domain\OAuth\OAuthScope;
use Symfony\Component\HttpFoundation\Request;

/**
 * The WWW-Authenticate challenge of an /api/ request refused, and where its protected resource
 * metadata are (RFC 9728): what an MCP client such as claude.ai follows to find the authorization
 * server. Only while the workspace's applications are on.
 */
final readonly class OAuthChallenge
{
    /** The protected resources of a workspace: the REST API, the MCP server. */
    public const array RESOURCES = ['api', 'mcp'];

    public function __construct(
        private OAuthApps $apps,
    ) {
    }

    /**
     * @param string|null $error  an RFC 6750 error code: invalid_token, insufficient_scope
     * @param string|null $scopes the scopes the request needs; the suggested ones when null
     */
    public function header(Request $request, ?string $error = null, ?string $scopes = null): string
    {
        $parameters = [];
        if (null !== $error) {
            $parameters[] = \sprintf('error="%s"', $error);
        }
        if ($this->apps->enabled()) {
            $parameters[] = \sprintf('resource_metadata="%s"', self::metadataUrl($request, '/mcp' === rawurldecode($request->getPathInfo()) ? 'mcp' : 'api'));
            $parameters[] = \sprintf('scope="%s"', $scopes ?? implode(' ', OAuthScope::suggested()));
        }

        return [] === $parameters ? 'Bearer' : 'Bearer '.implode(', ', $parameters);
    }

    /** The resource identifier: the workspace's origin and the resource's path. */
    public static function resource(Request $request, string $resource): string
    {
        return $request->getSchemeAndHttpHost().'/'.$resource;
    }

    /** Where its metadata are: the well-known path inserted before the resource's (RFC 9728, 3.1). */
    public static function metadataUrl(Request $request, string $resource): string
    {
        return $request->getSchemeAndHttpHost().'/.well-known/oauth-protected-resource/'.$resource;
    }
}
