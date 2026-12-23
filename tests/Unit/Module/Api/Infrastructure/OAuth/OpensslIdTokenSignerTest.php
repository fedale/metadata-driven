<?php

declare(strict_types=1);

namespace App\Tests\Unit\Module\Api\Infrastructure\OAuth;

use App\Module\Api\Infrastructure\OAuth\OpensslIdTokenSigner;
use PHPUnit\Framework\TestCase;

/**
 * The OpenID Connect keys over ext-openssl: RS256 tokens any JWT library reads, the JWKs that
 * check them, a second key published for rotation, and nothing forged accepted.
 */
final class OpensslIdTokenSignerTest extends TestCase
{
    private const string SIGNING = 'tests/Support/oidc/signing_key.pem';
    private const string PUBLISHED = 'tests/Support/oidc/published_key.pem';

    public function testNoKeyNoOpenIdConnect(): void
    {
        $signer = $this->signer('', '');

        self::assertFalse($signer->enabled());
        self::assertSame([], $signer->publicKeys());
        // A published key alone signs nothing: still off.
        self::assertFalse($this->signer('', self::PUBLISHED)->enabled());
    }

    public function testATokenSignedIsCheckedWithItsPublishedKey(): void
    {
        $signer = $this->signer(self::SIGNING, '');
        $jwt = $signer->sign(['sub' => 'someone', 'aud' => 'shop']);

        [$header, $payload, $signature] = explode('.', $jwt);
        $decodedHeader = json_decode(self::decode($header), true);
        self::assertIsArray($decodedHeader);
        self::assertSame('RS256', $decodedHeader['alg']);
        $keys = $signer->publicKeys();
        self::assertCount(1, $keys);
        self::assertSame($keys[0]['kid'], $decodedHeader['kid']);
        self::assertSame(['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256'], array_intersect_key($keys[0], ['kty' => 1, 'use' => 1, 'alg' => 1]));

        // Checked as a client does, with the public key rebuilt from the JWK's modulus and exponent.
        $public = openssl_pkey_get_details((openssl_pkey_get_private((string) file_get_contents(self::SIGNING))) ?: throw new \RuntimeException('No key.'));
        self::assertIsArray($public);
        self::assertIsArray($public['rsa']);
        self::assertIsString($public['rsa']['n']);
        self::assertIsString($public['key']);
        self::assertSame(self::encode($public['rsa']['n']), $keys[0]['n']);
        self::assertSame(1, openssl_verify($header.'.'.$payload, self::decode($signature), $public['key'], \OPENSSL_ALGO_SHA256));

        self::assertSame(['sub' => 'someone', 'aud' => 'shop'], $signer->verify($jwt));
    }

    public function testTheKidIsTheJwkThumbprint(): void
    {
        $jwk = $this->signer(self::SIGNING, '')->publicKeys()[0];

        // RFC 7638: SHA-256 of the required members, in lexicographic order.
        self::assertSame(self::encode(hash('sha256', json_encode(['e' => $jwk['e'], 'kty' => 'RSA', 'n' => $jwk['n']], \JSON_THROW_ON_ERROR), true)), $jwk['kid']);
    }

    public function testRotatingTheTokensOfEitherKeyAreChecked(): void
    {
        $before = $this->signer(self::SIGNING, '')->sign(['sub' => 'before']);
        // The next key published first, then signing, the previous one published in its place.
        $published = $this->signer(self::SIGNING, self::PUBLISHED);
        $rotated = $this->signer(self::PUBLISHED, self::SIGNING);

        self::assertCount(2, $published->publicKeys());
        self::assertSame($published->publicKeys()[1], $rotated->publicKeys()[0]);
        self::assertSame(['sub' => 'before'], $rotated->verify($before));
        self::assertSame(['sub' => 'after'], $published->verify($rotated->sign(['sub' => 'after'])));
        // Retired, its tokens are no more.
        self::assertNull($this->signer(self::PUBLISHED, '')->verify($before));
    }

    public function testNothingForgedIsAccepted(): void
    {
        $signer = $this->signer(self::SIGNING, '');
        [$header, , $signature] = explode('.', $signer->sign(['sub' => 'someone']));

        self::assertNull($signer->verify($header.'.'.self::encode('{"sub":"someone else"}').'.'.$signature));
        $none = self::encode(json_encode(['alg' => 'none', 'kid' => $signer->publicKeys()[0]['kid']], \JSON_THROW_ON_ERROR));
        self::assertNull($signer->verify($none.'.'.self::encode('{"sub":"someone"}').'.'));
        self::assertNull($signer->verify('not a token'));
        self::assertNull($this->signer(self::PUBLISHED, '')->verify($signer->sign(['sub' => 'someone'])));
    }

    public function testAKeyInTheVariableItself(): void
    {
        // As an environment variable holds it, its line breaks written "\n".
        $pem = str_replace("\n", '\n', (string) file_get_contents(self::SIGNING));

        self::assertSame($this->signer(self::SIGNING, '')->publicKeys(), $this->signer($pem, '')->publicKeys());
    }

    public function testAnUnreadableKeyIsAnError(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('OIDC_SIGNING_KEY names no file');

        $this->signer('tests/Support/oidc/missing.pem', '')->enabled();
    }

    private function signer(string $signing, string $published): OpensslIdTokenSigner
    {
        return new OpensslIdTokenSigner($signing, $published, \dirname(__DIR__, 6));
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $part): string
    {
        return (string) base64_decode(strtr($part, '-_', '+/'), true);
    }
}
