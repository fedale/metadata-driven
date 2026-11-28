<?php

declare(strict_types=1);

namespace App\Tests\Integration\Module\User\Session;

use App\Module\User\Application\Session\SessionRegistry;
use App\Module\User\Infrastructure\Redis\RedisSessionRegistry;
use App\Module\User\Infrastructure\SessionRegistryFactory;
use Symfony\Component\Cache\Adapter\RedisAdapter;

/**
 * The sessions' registry in Redis: the Compose service (make up), REDIS_URL as the Symfony CLI
 * gives it. Each test writes under a prefix of its own, removed afterwards.
 */
final class RedisSessionRegistryTest extends SessionRegistryTestCase
{
    private ?\Redis $redis = null;
    private string $prefix;

    protected function tearDown(): void
    {
        if (null !== $this->redis) {
            $iterator = null;
            while (false !== ($keys = $this->redis->scan($iterator, $this->prefix.'*', 100))) {
                if ([] !== $keys) {
                    $this->redis->del($keys);
                }
            }
        }
        parent::tearDown();
    }

    public function testTheFactoryMakesItFromADsn(): void
    {
        $factory = self::getContainer()->get(SessionRegistryFactory::class);

        self::assertInstanceOf(RedisSessionRegistry::class, $factory->create(self::dsn()));
        $this->expectException(\InvalidArgumentException::class);
        $factory->create('mysql://localhost');
    }

    protected function registry(): SessionRegistry
    {
        if (null === $this->redis) {
            $redis = RedisAdapter::createConnection(self::dsn());
            self::assertInstanceOf(\Redis::class, $redis);
            $this->redis = $redis;
            $this->prefix = 'md_test_'.bin2hex(random_bytes(4)).':';
        }

        return new RedisSessionRegistry($this->redis, 30 * 86400, $this->prefix);
    }

    private static function dsn(): string
    {
        $dsn = $_SERVER['REDIS_URL'] ?? $_ENV['REDIS_URL'] ?? getenv('REDIS_URL');

        return \is_string($dsn) && '' !== $dsn ? $dsn : 'redis://127.0.0.1:6379';
    }
}
