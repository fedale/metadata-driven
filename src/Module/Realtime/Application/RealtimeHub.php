<?php

declare(strict_types=1);

namespace App\Module\Realtime\Application;

use App\Shared\Workspace\CurrentWorkspace;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mercure\Hub;
use Symfony\Component\Mercure\Jwt\Grant;
use Symfony\Component\Mercure\Jwt\LcobucciFactory;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\Update;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The Mercure hub, a module of the web server (docker/frankenphp/Caddyfile): one private topic for
 * each member of each workspace, which a token opens to its member alone.
 *
 * Its key signs the tokens to publish and to subscribe. It is MERCURE_JWT_SECRET, or is worked out
 * from APP_SECRET, as docker/docker-entrypoint.sh does for the web server.
 */
final readonly class RealtimeHub
{
    /** Where the browsers find it, on the workspace's own host. */
    public const string PATH = '/.well-known/mercure';
    /** These three are the Caddyfile's. */
    public const string COOKIE = 'md_realtime';
    private const string ISSUER = 'metadata-driven';
    /** A name, not an address: the hub answers on every workspace's host. */
    private const string AUDIENCE = 'https://metadata-driven.invalid/hub';
    /** How long a page listens before it asks again who it is, in seconds. */
    public const int LIFETIME = 3600;

    private LcobucciFactory $tokens;

    public function __construct(
        #[Autowire('%env(MERCURE_URL)%')]
        private string $url,
        #[Autowire('%env(MERCURE_JWT_SECRET)%')]
        #[\SensitiveParameter]
        string $secret,
        #[Autowire('%kernel.secret%')]
        #[\SensitiveParameter]
        string $appSecret,
        private HttpClientInterface $http,
        private CurrentWorkspace $workspace,
    ) {
        $this->tokens = new LcobucciFactory('' === $secret ? hash_hmac('sha256', 'mercure', $appSecret) : $secret, jwtLifetime: null);
    }

    public function isSet(): bool
    {
        return '' !== $this->url;
    }

    /**
     * A member's topic in the current workspace.
     */
    public function topic(string $userId): string
    {
        return \sprintf('/workspaces/%s/members/%s', $this->workspace->id(), $userId);
    }

    /**
     * What lets a member listen to their topic, and to no other.
     */
    public function subscriberToken(string $userId): string
    {
        return $this->token(new Grant([Grant::ACTION_SUBSCRIBE], [$this->topic($userId)]), $userId, self::LIFETIME);
    }

    /**
     * @param list<string> $topics
     *
     * @throws \Symfony\Component\Mercure\Exception\ExceptionInterface
     */
    public function publish(array $topics, string $data): void
    {
        $token = $this->token(new Grant([Grant::ACTION_PUBLISH], $topics), 'application', 60);
        // The hub is next to the application: one that does not answer at once is down.
        new Hub($this->url, new StaticTokenProvider($token), httpClient: $this->http->withOptions(['timeout' => 2, 'max_duration' => 4]))
            ->publish(new Update($topics, $data, private: true));
    }

    private function token(Grant $grant, string $subject, int $seconds): string
    {
        return $this->tokens->create([$grant], [
            'iss' => self::ISSUER,
            'aud' => self::AUDIENCE,
            'sub' => $subject,
            'client_id' => self::ISSUER,
            'exp' => new \DateTimeImmutable("+$seconds seconds"),
        ]);
    }
}
