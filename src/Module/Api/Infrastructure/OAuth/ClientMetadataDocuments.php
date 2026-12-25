<?php

declare(strict_types=1);

namespace App\Module\Api\Infrastructure\OAuth;

use App\Module\Api\Domain\OAuth\ClientMetadataSource;
use App\Module\Api\Domain\OAuth\RedirectUris;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Client ID Metadata Documents (the MCP authorization specification, its recommended way): an
 * application's client_id is the https URL of a JSON document naming it and its redirect URIs,
 * read here. Only when a signed-in member opens the consent page (OAuthApps::forConsent()), never
 * from the server's own network, in 5 seconds and 64 KB at most; a public client only (no
 * private_key_jwt here: a client that declares it is taken only if it can also be public).
 */
#[AsAlias(ClientMetadataSource::class)]
final readonly class ClientMetadataDocuments implements ClientMetadataSource
{
    private const int MAX_BYTES = 65536;

    private HttpClientInterface $http;

    public function __construct(
        HttpClientInterface $http,
        #[Autowire(param: 'app.oauth.allow_private_networks')]
        bool $allowPrivateNetworks,
    ) {
        $this->http = $allowPrivateNetworks ? $http : new NoPrivateNetworkHttpClient($http);
    }

    /**
     * Whether a client_id is a document's address: https, with a path, no fragment nor credentials.
     */
    public function isDocumentUrl(string $clientId): bool
    {
        if (\strlen($clientId) > 255 || !str_starts_with($clientId, 'https://')) {
            return false;
        }
        $parts = parse_url($clientId);

        return false !== $parts && isset($parts['host']) && isset($parts['path']) && '/' !== $parts['path']
            && !isset($parts['fragment']) && !isset($parts['user']) && !isset($parts['pass']);
    }

    /**
     * @return array{name: string, redirect_uris: list<string>}|null null: unreadable, or not a valid
     *                                                               document for this client_id
     */
    public function read(string $clientId): ?array
    {
        if (!$this->isDocumentUrl($clientId)) {
            return null;
        }
        try {
            $response = $this->http->request('GET', $clientId, [
                'timeout' => 5,
                'max_duration' => 5,
                'max_redirects' => 0,
                'headers' => ['Accept' => 'application/json'],
            ]);
            if (200 !== $response->getStatusCode()) {
                return null;
            }
            $body = '';
            foreach ($this->http->stream($response) as $chunk) {
                $body .= $chunk->getContent();
                if (\strlen($body) > self::MAX_BYTES) {
                    $response->cancel();

                    return null;
                }
            }
        } catch (ExceptionInterface) {
            return null;
        }

        $document = json_decode($body, true);
        if (!\is_array($document) || ($document['client_id'] ?? null) !== $clientId) {
            return null;
        }
        $redirectUris = RedirectUris::parse($document['redirect_uris'] ?? null);
        if (!self::canBePublic($document) || null === $redirectUris) {
            return null;
        }
        $name = \is_string($document['client_name'] ?? null) ? trim($document['client_name']) : '';

        return [
            'name' => mb_substr('' !== $name ? $name : (string) parse_url($clientId, \PHP_URL_HOST), 0, 100),
            'redirect_uris' => $redirectUris,
        ];
    }

    /**
     * Whether the client can sign in as a public one, with PKCE and no credentials: its method is
     * `none`, or it names `none` among the methods it supports (ChatGPT's document declares
     * private_key_jwt, and lists `none` in token_endpoint_auth_methods_supported, a field outside
     * RFC 7591). This server's metadata offer no private_key_jwt, so such a client falls back on
     * `none`; its authorization codes still go to its own redirect URIs only.
     *
     * @param array<mixed> $document
     */
    private static function canBePublic(array $document): bool
    {
        if ('none' === ($document['token_endpoint_auth_method'] ?? 'none')) {
            return true;
        }
        $supported = $document['token_endpoint_auth_methods_supported'] ?? null;

        return \is_array($supported) && \in_array('none', $supported, true);
    }
}
