<?php

declare(strict_types=1);

namespace App\Module\Api\Infrastructure\OAuth;

use App\Module\Api\Application\OAuth\IdTokenSigner;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * IdTokenSigner over ext-openssl: RS256 is a SHA-256 RSA signature, and a JWK's modulus and
 * exponent are in openssl_pkey_get_details(); no JWT library needed.
 *
 * The keys come from the environment, OIDC_SIGNING_KEY and OIDC_PUBLISHED_KEY: a PEM private key
 * (its line breaks as they are, or written "\n"), or the path of a PEM file, relative to the
 * project's directory. They are read on first use, and kept: the environment doesn't change while
 * the process lives. A key's kid is its JWK thumbprint (RFC 7638).
 */
#[AsAlias(IdTokenSigner::class)]
final class OpensslIdTokenSigner implements IdTokenSigner
{
    /** @var list<array{key: \OpenSSLAsymmetricKey, public: \OpenSSLAsymmetricKey, jwk: array<string, string>}>|null the signing key first */
    private ?array $keys = null;

    public function __construct(
        #[Autowire('%env(OIDC_SIGNING_KEY)%')]
        private readonly string $signingKey,
        #[Autowire('%env(OIDC_PUBLISHED_KEY)%')]
        private readonly string $publishedKey,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    public function enabled(): bool
    {
        return [] !== $this->keys();
    }

    public function sign(array $claims): string
    {
        $signing = $this->keys()[0] ?? throw new \LogicException('OpenID Connect has no signing key: set OIDC_SIGNING_KEY.');
        $input = self::base64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $signing['jwk']['kid']], \JSON_THROW_ON_ERROR))
            .'.'.self::base64url(json_encode($claims, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
        if (!openssl_sign($input, $signature, $signing['key'], \OPENSSL_ALGO_SHA256) || !\is_string($signature)) {
            throw new \RuntimeException('The ID token could not be signed.');
        }

        return $input.'.'.self::base64url($signature);
    }

    public function verify(string $jwt): ?array
    {
        $parts = explode('.', $jwt);
        if (3 !== \count($parts)) {
            return null;
        }
        $header = json_decode(self::decode($parts[0]), true);
        $claims = json_decode(self::decode($parts[1]), true);
        // RS256 only, whatever the header says: "none" or an HMAC keyed with the public key is
        // how a JWT is forged.
        if (!\is_array($header) || !\is_array($claims) || 'RS256' !== ($header['alg'] ?? null)) {
            return null;
        }
        foreach ($this->keys() as $key) {
            if (($header['kid'] ?? null) === $key['jwk']['kid']) {
                return 1 === openssl_verify($parts[0].'.'.$parts[1], self::decode($parts[2]), $key['public'], \OPENSSL_ALGO_SHA256)
                    ? array_filter($claims, is_string(...), \ARRAY_FILTER_USE_KEY)
                    : null;
            }
        }

        return null;
    }

    public function publicKeys(): array
    {
        return array_map(static fn (array $key): array => $key['jwk'], $this->keys());
    }

    /**
     * @return list<array{key: \OpenSSLAsymmetricKey, public: \OpenSSLAsymmetricKey, jwk: array<string, string>}>
     */
    private function keys(): array
    {
        if (null !== $this->keys) {
            return $this->keys;
        }
        $keys = [];
        if ('' !== trim($this->signingKey)) {
            $keys[] = $this->load($this->signingKey, 'OIDC_SIGNING_KEY');
            if ('' !== trim($this->publishedKey)) {
                $keys[] = $this->load($this->publishedKey, 'OIDC_PUBLISHED_KEY');
            }
        }

        return $this->keys = $keys;
    }

    /**
     * @return array{key: \OpenSSLAsymmetricKey, public: \OpenSSLAsymmetricKey, jwk: array<string, string>}
     */
    private function load(string $value, string $name): array
    {
        $value = trim($value);
        if (!str_starts_with($value, '-----BEGIN')) {
            $path = str_starts_with($value, '/') ? $value : $this->projectDir.'/'.$value;
            $value = is_file($path) ? (string) file_get_contents($path) : throw new \RuntimeException(\sprintf('%s names no file: %s.', $name, $path));
        }
        $key = openssl_pkey_get_private(str_replace('\n', "\n", $value));
        $details = false === $key ? false : openssl_pkey_get_details($key);
        $rsa = false === $details || \OPENSSL_KEYTYPE_RSA !== $details['type'] || $details['bits'] < 2048 ? null : $details['rsa'] ?? null;
        $public = false === $details || !\is_string($details['key'] ?? null) ? false : openssl_pkey_get_public($details['key']);
        if (false === $key || false === $public || !\is_array($rsa) || !\is_string($rsa['e'] ?? null) || !\is_string($rsa['n'] ?? null)) {
            throw new \RuntimeException(\sprintf('%s is no RSA private key of 2048 bits at least, in PEM.', $name));
        }
        $e = self::base64url($rsa['e']);
        $n = self::base64url($rsa['n']);
        // RFC 7638: the required members, in lexicographic order, no whitespace.
        $kid = self::base64url(hash('sha256', '{"e":"'.$e.'","kty":"RSA","n":"'.$n.'"}', true));

        return ['key' => $key, 'public' => $public, 'jwk' => ['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => $kid, 'n' => $n, 'e' => $e]];
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $part): string
    {
        $bytes = base64_decode(strtr($part, '-_', '+/'), true);

        return false === $bytes ? '' : $bytes;
    }
}
