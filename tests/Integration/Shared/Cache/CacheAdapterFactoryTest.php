<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\Cache;

use App\Shared\Infrastructure\Cache\CacheAdapterFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The store of the shared caches (rbac.cache, settings.cache), chosen by SHARED_CACHE_DSN: files by
 * default, or a Redis server that two processes naming it share (the web server and the worker of
 * the Docker stack). The tests' own pools are in memory (cache.yaml, fedale_setting.yaml), so the
 * adapters are made here.
 */
final class CacheAdapterFactoryTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/md-cache-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
    }

    public function testFilesWhenTheDsnIsEmpty(): void
    {
        $pool = CacheAdapterFactory::create('rbac', 0, '', $this->directory);

        self::assertInstanceOf(FilesystemAdapter::class, $pool);
        $this->assertRoundTrip($pool, CacheAdapterFactory::create('rbac', 0, '', $this->directory));
        self::assertDirectoryExists($this->directory.'/rbac');
    }

    public function testRedisIsSharedByEveryPoolNamingIt(): void
    {
        $namespace = 'rbac-test-'.bin2hex(random_bytes(4));
        $pool = CacheAdapterFactory::create($namespace, 0, self::redisDsn(), $this->directory);

        self::assertInstanceOf(RedisAdapter::class, $pool);
        try {
            // Another process's pool: a role written by one is read by the other.
            $this->assertRoundTrip($pool, CacheAdapterFactory::create($namespace, 0, self::redisDsn(), $this->directory));
        } finally {
            $pool->clear();
        }
        self::assertDirectoryDoesNotExist($this->directory);
    }

    public function testRedisIsReachedOnlyWhenTheCacheIsRead(): void
    {
        // Nothing listens there: building the pool must not fail, only using it.
        self::assertInstanceOf(RedisAdapter::class, CacheAdapterFactory::create('rbac', 0, 'redis://127.0.0.1:1', $this->directory));
    }

    public function testAnotherStoreIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The cache DSN "memcached:…" is not supported');

        CacheAdapterFactory::create('rbac', 0, 'memcached://secret@localhost', $this->directory);
    }

    private function assertRoundTrip(AdapterInterface $writer, AdapterInterface $reader): void
    {
        $item = $writer->getItem('fedale_rbac.items.1');
        $writer->save($item->set(['ROLE_ADMIN' => ['record.book.read']]));

        $read = $reader->getItem('fedale_rbac.items.1');
        self::assertTrue($read->isHit());
        self::assertSame(['ROLE_ADMIN' => ['record.book.read']], $read->get());

        $reader->deleteItem('fedale_rbac.items.1');
        self::assertFalse($writer->getItem('fedale_rbac.items.1')->isHit());
    }

    private static function redisDsn(): string
    {
        $dsn = $_SERVER['REDIS_URL'] ?? $_ENV['REDIS_URL'] ?? getenv('REDIS_URL');

        return \is_string($dsn) && '' !== $dsn ? $dsn : 'redis://127.0.0.1:6379';
    }
}
