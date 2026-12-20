<?php

declare(strict_types=1);

namespace App\Module\Api\Infrastructure\OAuth\Entity;

use App\Module\Api\Domain\OAuth\OAuthClient;
use League\OAuth2\Server\Entities\ClientEntityInterface;

/**
 * An application, as league/oauth2-server sees it: identified by its client_id, the one it sends.
 */
final readonly class ClientEntity implements ClientEntityInterface
{
    public function __construct(
        public OAuthClient $client,
    ) {
    }

    public function getIdentifier(): string
    {
        return '' !== $this->client->clientId ? $this->client->clientId : throw new \LogicException('An application has a client_id.');
    }

    public function getName(): string
    {
        return $this->client->name;
    }

    public function getRedirectUri(): array
    {
        return $this->client->redirectUris;
    }

    public function isConfidential(): bool
    {
        return $this->client->confidential;
    }

    /** The authorization code, and its refresh: no other grant here. */
    public function supportsGrantType(string $grantType): bool
    {
        return \in_array($grantType, ['authorization_code', 'refresh_token'], true);
    }
}
