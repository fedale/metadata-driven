<?php

declare(strict_types=1);

namespace App\Module\User\Infrastructure;

use App\Module\User\Application\Session\SessionRegistry;
use App\Module\User\Infrastructure\Dbal\DbalSessionRegistry;
use App\Module\User\Infrastructure\Redis\RedisSessionRegistry;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The storage of the sessions' registry, chosen by SECURITY_SESSION_REGISTRY (services.yaml):
 * `postgres` (core.app_user_session), or the DSN of a Redis server (`redis://host:6379`, `rediss://…`
 * for TLS, with `?dbindex=` or a password as symfony/cache reads them).
 */
final class SessionRegistryFactory
{
    public const string POSTGRES = 'postgres';

    public function __construct(
        private readonly DbalSessionRegistry $postgres,
        #[Autowire(param: 'app.session.keep_days')]
        private readonly int $keepDays,
        #[Autowire(param: 'app.session.redis_prefix')]
        private readonly string $redisPrefix,
    ) {
    }

    public function create(string $storage): SessionRegistry
    {
        if (self::POSTGRES === $storage) {
            return $this->postgres;
        }
        if (!str_starts_with($storage, 'redis:') && !str_starts_with($storage, 'rediss:')) {
            throw new \InvalidArgumentException(\sprintf('SECURITY_SESSION_REGISTRY is "postgres" or the DSN of a Redis server (redis://…), not "%s".', $storage));
        }
        $redis = RedisAdapter::createConnection($storage);
        if (!$redis instanceof \Redis) {
            throw new \InvalidArgumentException('The sessions\' registry needs the redis extension, and one Redis server (no cluster).');
        }

        return new RedisSessionRegistry($redis, $this->keepDays * 86400, $this->redisPrefix);
    }
}
