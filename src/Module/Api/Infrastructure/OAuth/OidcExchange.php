<?php

declare(strict_types=1);

namespace App\Module\Api\Infrastructure\OAuth;

use Symfony\Contracts\Service\ResetInterface;

/**
 * What OpenID Connect carries through league/oauth2-server, which knows nothing of it, within one
 * request: the nonce of an authorization, from the page to the code it issues (kept with it);
 * then, at the token endpoint, whether a code is being exchanged (an ID token goes with the first
 * access token only, never with a refresh), its nonce, and the issuer.
 *
 * Reset between requests: the services live on in a worker.
 */
final class OidcExchange implements ResetInterface
{
    private ?string $authorizationNonce = null;

    private bool $codeExchanged = false;

    private ?string $codeNonce = null;

    private string $issuer = '';

    public function authorizing(?string $nonce): void
    {
        $this->authorizationNonce = $nonce;
    }

    public function authorizationNonce(): ?string
    {
        return $this->authorizationNonce;
    }

    public function exchanging(string $issuer): void
    {
        $this->issuer = $issuer;
        $this->codeExchanged = false;
        $this->codeNonce = null;
    }

    public function codeExchanged(?string $nonce): void
    {
        $this->codeExchanged = true;
        $this->codeNonce = $nonce;
    }

    public function isCodeExchange(): bool
    {
        return $this->codeExchanged;
    }

    public function codeNonce(): ?string
    {
        return $this->codeNonce;
    }

    public function issuer(): string
    {
        return $this->issuer;
    }

    public function reset(): void
    {
        $this->authorizationNonce = null;
        $this->codeExchanged = false;
        $this->codeNonce = null;
        $this->issuer = '';
    }
}
