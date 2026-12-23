<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\Api;

use App\Module\Access\Application\PermissionSynchronizer;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Module\Api\Application\OAuth\OAuthApps;
use App\Module\Metadata\Contract\MetadataManagerInterface;
use App\Module\User\Contract\UserManagerInterface;
use App\Module\User\Infrastructure\Security\UserProvider;
use App\Tests\Support\SignsIn;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * OpenID Connect over the authorization server (phase 4 of docs/internal/portal-plan.md), for a
 * members' application: discovery, the ID token of a code (nonce, audience, signature checked as
 * a client does), user info, RP-initiated sign-out. The test keys are phpunit.dist.xml's.
 */
final class OidcTest extends WebTestCase
{
    use SignsIn;

    private const string MEMBER = 'ada@example.com';
    private const string REDIRECT = 'https://app.example/callback';
    private const string VERIFIER = 'verifierverifierverifierverifierverifierverifierverifierverifier';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $limits = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $limits);
        $limits->clear();
        $metadata = self::getContainer()->get(MetadataManagerInterface::class);
        $metadata->createObject('employee', 'Employee', 'Employees');
        $metadata->createField('employee', 'name', 'text', 'Name', required: true);
        self::getContainer()->get(PermissionSynchronizer::class)->syncAll();
        self::getContainer()->get(WorkspaceRolesInterface::class)->createRole('ROLE_CLERK', 'Clerk', [Permissions::record('employee', RecordAction::Read)]);
    }

    public function testOffWhileTheApplicationsAre(): void
    {
        $this->client->request('GET', '/.well-known/openid-configuration');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/oauth/jwks');
        self::assertResponseStatusCodeSame(404);
    }

    public function testDiscovery(): void
    {
        $this->enable();

        $configuration = $this->get('/.well-known/openid-configuration');
        self::assertSame('http://localhost', $configuration['issuer']);
        self::assertSame('http://localhost/oauth/authorize', $configuration['authorization_endpoint']);
        self::assertSame('http://localhost/oauth/userinfo', $configuration['userinfo_endpoint']);
        self::assertSame('http://localhost/oauth/jwks', $configuration['jwks_uri']);
        self::assertSame('http://localhost/oauth/logout', $configuration['end_session_endpoint']);
        self::assertSame(['RS256'], $configuration['id_token_signing_alg_values_supported']);
        self::assertIsArray($configuration['scopes_supported']);
        self::assertContains('openid', $configuration['scopes_supported']);
        self::assertSame('*', $this->client->getResponse()->headers->get('Access-Control-Allow-Origin'));

        // Two keys: the signing one, and the one published next to it.
        $keys = $this->get('/oauth/jwks')['keys'];
        self::assertIsArray($keys);
        self::assertCount(2, $keys);

        $server = $this->get('/.well-known/oauth-authorization-server');
        self::assertIsArray($server['scopes_supported']);
        self::assertContains('email', $server['scopes_supported']);
    }

    public function testTheIdTokenOfACode(): void
    {
        $this->enable();
        $this->member();
        $clientId = $this->register();

        $crawler = $this->client->request('GET', '/oauth/authorize?'.http_build_query($this->authorization($clientId, 'openid profile email') + ['nonce' => 'n-0S6_WzA2Mj']));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Know your email address', $crawler->filter('ul')->text());
        $this->client->submit($crawler->selectButton('Allow')->form());
        $tokens = $this->exchange($clientId);

        self::assertIsString($tokens['id_token']);
        $claims = $this->verified($tokens['id_token']);
        $profile = self::getContainer()->get(UserManagerInterface::class)->profile(self::MEMBER);
        self::assertSame('http://localhost', $claims['iss']);
        self::assertSame($profile->userId, $claims['sub']);
        self::assertSame([$clientId, $clientId], [$claims['aud'], $claims['azp']]);
        self::assertSame('n-0S6_WzA2Mj', $claims['nonce']);
        self::assertSame(['Ada Lovelace', 'Ada', 'Lovelace'], [$claims['name'], $claims['given_name'], $claims['family_name']]);
        // Made with a password typed, the member never followed a link mailed to the address.
        self::assertSame([self::MEMBER, false], [$claims['email'], $claims['email_verified']]);
        self::assertIsInt($claims['exp']);
        self::assertIsInt($claims['iat']);
        self::assertSame(300, $claims['exp'] - $claims['iat']);

        // User info, as the scopes allow.
        $this->client->request('GET', '/oauth/userinfo', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$tokens['access_token']]);
        self::assertResponseIsSuccessful();
        self::assertSame(['sub' => $profile->userId, 'name' => 'Ada Lovelace', 'given_name' => 'Ada', 'family_name' => 'Lovelace', 'email' => self::MEMBER, 'email_verified' => false], $this->decoded());

        // A refresh brings no ID token.
        $refreshed = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $clientId]);
        self::assertResponseIsSuccessful();
        self::assertArrayNotHasKey('id_token', $refreshed);
    }

    public function testWithoutOpenIdNoIdTokenNorUserInfo(): void
    {
        $this->enable();
        $this->member();
        $clientId = $this->register();

        $crawler = $this->client->request('GET', '/oauth/authorize?'.http_build_query($this->authorization($clientId, 'records:read email')));
        $this->client->submit($crawler->selectButton('Allow')->form());
        $tokens = $this->exchange($clientId);
        self::assertNull($tokens['id_token']);

        $this->client->request('GET', '/oauth/userinfo', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$tokens['access_token']]);
        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString('insufficient_scope', (string) $this->client->getResponse()->headers->get('WWW-Authenticate'));
        $this->client->request('GET', '/oauth/userinfo', server: ['HTTP_AUTHORIZATION' => 'Bearer mdo_unknown']);
        self::assertResponseStatusCodeSame(401);
    }

    public function testOnlyTheOpenIdScopeWithoutTheOthers(): void
    {
        $this->enable();
        $this->member();
        $clientId = $this->register();

        $this->client->request('GET', '/oauth/authorize?'.http_build_query($this->authorization($clientId, 'openid')));
        $this->client->submit($this->client->getCrawler()->selectButton('Allow')->form());
        $tokens = $this->exchange($clientId);
        self::assertIsString($tokens['id_token']);
        $claims = $this->verified($tokens['id_token']);
        self::assertArrayNotHasKey('email', $claims);
        self::assertArrayNotHasKey('name', $claims);
        self::assertArrayNotHasKey('nonce', $claims);

        // It signs its user in, and reads nothing: no records:read implied, the API refuses it.
        $this->client->request('GET', '/oauth/userinfo', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$tokens['access_token']]);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/api/v1/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$tokens['access_token']]);
        self::assertResponseStatusCodeSame(401);
        self::assertStringContainsString('only OpenID Connect', (string) $this->client->getResponse()->getContent());
    }

    public function testAMembersAddressIsVerifiedOnceALinkMailedToItWasFollowed(): void
    {
        $this->enable();
        $this->member();
        $users = self::getContainer()->get(UserManagerInterface::class);
        $reset = $users->requestPasswordReset(self::MEMBER);
        self::assertNotNull($reset);
        $users->resetPassword($reset->token, 'another horse battery staple');
        // The reset signed every session out: in again.
        $this->client->loginUser(self::getContainer()->get(UserProvider::class)->loadUserByIdentifier(self::MEMBER));
        $clientId = $this->register();

        $this->client->request('GET', '/oauth/authorize?'.http_build_query($this->authorization($clientId, 'openid email')));
        $this->client->submit($this->client->getCrawler()->selectButton('Allow')->form());
        $tokens = $this->exchange($clientId);
        self::assertIsString($tokens['id_token']);

        self::assertTrue($this->verified($tokens['id_token'])['email_verified']);
    }

    public function testATooLongNonceIsRefused(): void
    {
        $this->enable();
        $this->member();
        $clientId = $this->register();

        $this->client->request('GET', '/oauth/authorize?'.http_build_query($this->authorization($clientId, 'openid') + ['nonce' => str_repeat('n', 256)]));
        self::assertResponseStatusCodeSame(400);
    }

    public function testTheApplicationSignsItsMemberOut(): void
    {
        $this->enable();
        $this->member();
        $clientId = $this->register();
        $this->client->request('GET', '/oauth/authorize?'.http_build_query($this->authorization($clientId, 'openid')));
        $this->client->submit($this->client->getCrawler()->selectButton('Allow')->form());
        $idToken = $this->exchange($clientId)['id_token'];
        self::assertIsString($idToken);

        // Back to an address that isn't the application's: refused, the member still signed in.
        $this->client->request('GET', '/oauth/logout?'.http_build_query(['id_token_hint' => $idToken, 'post_logout_redirect_uri' => 'https://elsewhere.example/']));
        self::assertResponseStatusCodeSame(400);
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        // No ID token: refused.
        $this->client->request('GET', '/oauth/logout?'.http_build_query(['post_logout_redirect_uri' => self::REDIRECT]));
        self::assertResponseStatusCodeSame(400);

        $this->client->request('GET', '/oauth/logout?'.http_build_query(['id_token_hint' => $idToken, 'post_logout_redirect_uri' => self::REDIRECT, 'state' => 'bye']));
        self::assertResponseRedirects(self::REDIRECT.'?state=bye', 303);
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');
    }

    public function testAnotherMembersIdTokenSignsNoOneOut(): void
    {
        $this->enable();
        $this->member();
        $clientId = $this->register();
        $this->client->request('GET', '/oauth/authorize?'.http_build_query($this->authorization($clientId, 'openid')));
        $this->client->submit($this->client->getCrawler()->selectButton('Allow')->form());
        $idToken = $this->exchange($clientId)['id_token'];
        self::assertIsString($idToken);

        self::signIn($this->client, 'grace@example.com', ['ROLE_CLERK']);
        $this->client->request('GET', '/oauth/logout?'.http_build_query(['id_token_hint' => $idToken]));
        self::assertResponseRedirects('/login', 303);
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
    }

    private function enable(): void
    {
        self::getContainer()->get(OAuthApps::class)->enable(true);
    }

    private function member(): void
    {
        self::signIn($this->client, self::MEMBER, ['ROLE_CLERK', Permissions::API_TOKENS]);
    }

    private function register(): string
    {
        $this->client->request('POST', '/oauth/register', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode([
            'client_name' => 'Test app',
            'redirect_uris' => [self::REDIRECT],
            'token_endpoint_auth_method' => 'none',
        ], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $registered = $this->decoded();
        self::assertIsString($registered['client_id']);
        self::assertIsString($registered['scope']);
        self::assertStringContainsString('openid', $registered['scope']);

        return $registered['client_id'];
    }

    /**
     * @return array<string, string>
     */
    private function authorization(string $clientId, string $scope): array
    {
        return [
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'scope' => $scope,
            'state' => 'state-1',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', self::VERIFIER, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];
    }

    /**
     * The redirect back to the application, its code exchanged.
     *
     * @return array{access_token: string, refresh_token: string, id_token: string|null}
     */
    private function exchange(string $clientId): array
    {
        self::assertResponseStatusCodeSame(302);
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::REDIRECT.'?', $location);
        parse_str((string) parse_url($location, \PHP_URL_QUERY), $query);
        self::assertIsString($query['code'] ?? null);
        $tokens = $this->token(['grant_type' => 'authorization_code', 'code' => $query['code'], 'redirect_uri' => self::REDIRECT, 'client_id' => $clientId, 'code_verifier' => self::VERIFIER]);
        self::assertIsString($tokens['access_token'] ?? null, (string) $this->client->getResponse()->getContent());
        self::assertIsString($tokens['refresh_token'] ?? null);
        $idToken = $tokens['id_token'] ?? null;
        self::assertTrue(null === $idToken || \is_string($idToken));

        return ['access_token' => $tokens['access_token'], 'refresh_token' => $tokens['refresh_token'], 'id_token' => $idToken];
    }

    /**
     * The ID token's claims, its signature checked as a client does: with the key of its kid
     * among the published ones, rebuilt from the JWK's modulus and exponent.
     *
     * @return array<string, mixed>
     */
    private function verified(string $jwt): array
    {
        [$header, $payload, $signature] = explode('.', $jwt);
        $decodedHeader = json_decode(self::decode($header), true);
        self::assertIsArray($decodedHeader);
        self::assertSame('RS256', $decodedHeader['alg']);
        $keys = $this->get('/oauth/jwks')['keys'];
        self::assertIsArray($keys);
        $jwk = array_values(array_filter($keys, static fn (mixed $key): bool => \is_array($key) && ($key['kid'] ?? null) === $decodedHeader['kid']))[0] ?? null;
        self::assertIsArray($jwk);
        self::assertIsString($jwk['n']);
        self::assertIsString($jwk['e']);
        self::assertSame(1, openssl_verify($header.'.'.$payload, self::decode($signature), self::publicKey(self::decode($jwk['n']), self::decode($jwk['e'])), \OPENSSL_ALGO_SHA256));
        $claims = json_decode(self::decode($payload), true);
        self::assertIsArray($claims);
        $named = [];
        foreach ($claims as $name => $value) {
            $named[(string) $name] = $value;
        }

        return $named;
    }

    /** A PEM public key from an RSA modulus and exponent (DER: SubjectPublicKeyInfo). */
    private static function publicKey(string $n, string $e): string
    {
        $integer = static fn (string $bytes): string => "\x02".self::length(\strlen(\ord($bytes[0]) > 0x7F ? "\0".$bytes : $bytes)).(\ord($bytes[0]) > 0x7F ? "\0".$bytes : $bytes);
        $sequence = static fn (string $content): string => "\x30".self::length(\strlen($content)).$content;
        $rsaKey = $sequence($integer($n).$integer($e));
        $bitString = "\x03".self::length(\strlen($rsaKey) + 1)."\0".$rsaKey;
        $algorithm = $sequence("\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00");

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($sequence($algorithm.$bitString)), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    private static function length(int $length): string
    {
        if ($length < 0x80) {
            return \chr($length);
        }
        $bytes = ltrim(pack('N', $length), "\0");

        return \chr(0x80 | \strlen($bytes)).$bytes;
    }

    private static function decode(string $part): string
    {
        return (string) base64_decode(strtr($part, '-_', '+/'), true);
    }

    /**
     * @param array<string, string> $parameters
     *
     * @return array<string, mixed>
     */
    private function token(array $parameters): array
    {
        $this->client->request('POST', '/oauth/token', $parameters);

        return $this->decoded();
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $path): array
    {
        $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();

        return $this->decoded();
    }

    /**
     * @return array<string, mixed>
     */
    private function decoded(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);
        $members = [];
        foreach (\is_array($decoded) ? $decoded : [] as $name => $value) {
            $members[(string) $name] = $value;
        }

        return $members;
    }
}
