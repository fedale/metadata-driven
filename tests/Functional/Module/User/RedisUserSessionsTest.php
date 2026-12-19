<?php

declare(strict_types=1);

namespace App\Tests\Functional\Module\User;

use Doctrine\DBAL\Connection;
use Symfony\Component\Cache\Adapter\RedisAdapter;

/**
 * The same sessions as UserSessionsTest, their registry in Redis (SECURITY_SESSION_REGISTRY): the
 * Compose service, REDIS_URL as the Symfony CLI gives it, under the tests' prefix.
 */
final class RedisUserSessionsTest extends UserSessionsTest
{
    private const string PREFIX = 'md_test:';

    protected function setUp(): void
    {
        $_ENV['SECURITY_SESSION_REGISTRY'] = $_SERVER['SECURITY_SESSION_REGISTRY'] = self::dsn();
        parent::setUp();
    }

    public function testTheSessionsAreKeptInRedis(): void
    {
        $this->signInWithPassword();

        $redis = RedisAdapter::createConnection(self::dsn());
        self::assertInstanceOf(\Redis::class, $redis);
        $keys = $redis->keys(self::PREFIX.'session:*');
        self::assertIsArray($keys);
        self::assertCount(1, $keys);
        self::assertSame(0, self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM core.app_user_session'));
    }

    protected function tearDown(): void
    {
        $redis = RedisAdapter::createConnection(self::dsn());
        self::assertInstanceOf(\Redis::class, $redis);
        $iterator = null;
        while (false !== ($keys = $redis->scan($iterator, self::PREFIX.'*', 100))) {
            if ([] !== $keys) {
                $redis->del($keys);
            }
        }
        unset($_ENV['SECURITY_SESSION_REGISTRY'], $_SERVER['SECURITY_SESSION_REGISTRY']);
        parent::tearDown();
    }

    private static function dsn(): string
    {
        $dsn = $_SERVER['REDIS_URL'] ?? $_ENV['REDIS_URL'] ?? getenv('REDIS_URL');

        return \is_string($dsn) && '' !== $dsn ? $dsn : 'redis://127.0.0.1:6379';
    }
}
