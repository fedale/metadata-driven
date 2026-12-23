<?php

declare(strict_types=1);

namespace App\Module\Api\Application\OAuth;

/**
 * The installation's OpenID Connect keys (docs/api.md#openid-connect): one signs the ID tokens
 * (RS256), and one more may be published next to it, the next key before it is used or the
 * previous one while the tokens it signed are still around. None configured, OpenID Connect is
 * off: its scopes are refused, its endpoints answer 404.
 */
interface IdTokenSigner
{
    public function enabled(): bool;

    /**
     * The claims signed as a JWT (RS256, the signing key's kid in the header).
     *
     * @param array<string, mixed> $claims
     */
    public function sign(array $claims): string;

    /**
     * The JWT's claims if one of the published keys signed it (RS256), else null. Its expiry is
     * the caller's to check: an ID token hint of a sign-out may have expired.
     *
     * @return array<string, mixed>|null
     */
    public function verify(string $jwt): ?array;

    /**
     * The public keys, as a JWK Set's "keys" (RFC 7517): the signing key first.
     *
     * @return list<array<string, string>>
     */
    public function publicKeys(): array;
}
