<?php

declare(strict_types=1);

namespace App\Module\Api\Infrastructure\OAuth\Entity;

use League\OAuth2\Server\CryptKeyInterface;

/**
 * league/oauth2-server asks for a private key to sign its JWT access tokens; ours are opaque
 * (AccessTokenEntity), so none is ever read. Should one be, it fails loudly.
 */
final class UnusedSigningKey implements CryptKeyInterface
{
    public function getKeyPath(): string
    {
        throw new \LogicException('The access tokens are opaque: no signing key.');
    }

    public function getPassPhrase(): ?string
    {
        return null;
    }

    public function getKeyContents(): string
    {
        throw new \LogicException('The access tokens are opaque: no signing key.');
    }
}
