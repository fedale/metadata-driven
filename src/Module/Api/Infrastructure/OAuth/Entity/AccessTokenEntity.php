<?php

declare(strict_types=1);

namespace App\Module\Api\Infrastructure\OAuth\Entity;

use League\OAuth2\Server\CryptKeyInterface;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\Traits\TokenEntityTrait;

/**
 * An access token, opaque: "mdo_" and its random identifier (80 hexadecimal digits, from
 * league/oauth2-server), kept as the SHA-256 of the identifier. No JWT, so no signing key: a
 * revoked token stops at once (docs/internal/rest-api-plan.md, phase 5, decision 5).
 */
final class AccessTokenEntity implements AccessTokenEntityInterface
{
    use EntityTrait;
    use TokenEntityTrait;

    /** The mark of an application's token, as md_ is a key's and mdp_ a personal token's. */
    public const string MARK = 'mdo_';

    public function setPrivateKey(CryptKeyInterface $privateKey): void
    {
        // Not signed: opaque.
    }

    public function toString(): string
    {
        return self::MARK.$this->getIdentifier();
    }

    /** What the table keeps of a token, given its whole text or its identifier. */
    public static function hash(string $token): string
    {
        return hash('sha256', str_starts_with($token, self::MARK) ? substr($token, \strlen(self::MARK)) : $token);
    }
}
