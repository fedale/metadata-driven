<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Cache;

use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Marshaller\MarshallerInterface;

/**
 * A cache pool whose store is chosen by a DSN, read at runtime (the abstract service
 * app.cache.adapter.shared, services.yaml; the pools rbac.cache and settings.cache, cache.yaml, with
 * SHARED_CACHE_DSN):
 *
 * - empty (the default): files in the directory given, as the "app" pool;
 * - `redis://host:6379` (or `rediss://`, `valkey://`, `valkeys://`, Symfony's Redis DSN with its
 *   options): a Redis server, shared by every server and container that names it.
 *
 * The arguments come in the order of Symfony's own adapters: the cache.pool tag's compiler pass
 * (CachePoolPass) puts the pool's namespace and default lifetime in the first two.
 */
final class CacheAdapterFactory
{
    public static function create(
        string $namespace,
        int $defaultLifetime,
        #[\SensitiveParameter] string $dsn,
        string $directory,
        ?MarshallerInterface $marshaller = null,
    ): AdapterInterface {
        if ('' === $dsn) {
            return new FilesystemAdapter($namespace, $defaultLifetime, $directory, $marshaller);
        }
        $scheme = strtolower((string) strstr($dsn, ':', true));
        if (\in_array($scheme, ['redis', 'rediss', 'valkey', 'valkeys'], true)) {
            // Lazy: the server is reached on the first read, not when the container builds the pool.
            return new RedisAdapter(RedisAdapter::createConnection($dsn, ['lazy' => true]), $namespace, $defaultLifetime, $marshaller);
        }

        throw new \InvalidArgumentException(\sprintf('The cache DSN "%s:…" is not supported: leave it empty for files, or give a Redis DSN (redis://host:6379).', $scheme));
    }
}
