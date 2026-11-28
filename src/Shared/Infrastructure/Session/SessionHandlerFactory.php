<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Session;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\SessionHandlerFactory as SymfonySessionHandlerFactory;

/**
 * Where PHP keeps the sessions, chosen by SESSION_DSN (docs/getting-started.md, "Sessions";
 * framework.yaml's handler_id):
 *
 * - `file://` (the default): PHP's own directory, session.save_path, as without the setting;
 *   `file:///a/directory` another one;
 * - `postgres`: the application's database (the Doctrine connection's parameters, so the tests'
 *   database in the tests), the table core.session, on a PDO connection of its own: the session's
 *   lock, a transaction held for the request, never mixes with the application's transactions;
 * - `redis://host:6379` (or `rediss://`, `valkey://`): a Redis server, the keys under
 *   app.session.php_prefix unless the DSN gives `?prefix=`;
 * - any other DSN Symfony's own factory reads (`pgsql://` on another database, `memcached://`…).
 */
final class SessionHandlerFactory
{
    public const string POSTGRES = 'postgres';

    /** PdoSessionHandler's table (migration Version20261128160000). */
    public const string TABLE = 'core.session';

    public function __construct(
        private readonly Connection $connection,
        #[Autowire(param: 'app.session.php_prefix')]
        private readonly string $redisPrefix,
    ) {
    }

    public function create(#[\SensitiveParameter] string $dsn): \SessionHandlerInterface
    {
        if (self::POSTGRES === $dsn) {
            [$pdoDsn, $user, $password] = $this->postgresConnection();

            return new PdoSessionHandler($pdoDsn, ['db_table' => self::TABLE, 'db_username' => $user, 'db_password' => $password]);
        }
        if ('' === $dsn) {
            throw new \InvalidArgumentException('SESSION_DSN is empty: file:// keeps the sessions in PHP\'s own directory.');
        }

        return SymfonySessionHandlerFactory::createHandler($dsn, ['prefix' => $this->redisPrefix]);
    }

    /**
     * The libpq settings of the Doctrine connection that go into a PDO DSN: those its pdo_pgsql
     * driver passes (Doctrine\DBAL\Driver\PDO\PgSQL\Driver). The TLS ones above all: without them a
     * database asking for sslmode=verify-full would be reached with libpq's default, which does not
     * verify the server.
     */
    private const array DSN_PARAMS = ['host', 'port', 'dbname', 'sslmode', 'sslrootcert', 'sslcert', 'sslkey', 'sslcrl', 'application_name', 'gssencmode'];

    /**
     * The PDO DSN, user and password of the application's database, from the Doctrine connection's
     * parameters, the same as Doctrine's own connection.
     *
     * @return array{string, ?string, ?string}
     */
    public function postgresConnection(): array
    {
        $params = $this->connection->getParams();
        $text = static fn (string $name): ?string => isset($params[$name]) && (\is_string($params[$name]) || \is_int($params[$name])) && '' !== (string) $params[$name] ? (string) $params[$name] : null;
        $parts = [];
        foreach (self::DSN_PARAMS as $param) {
            if (null !== $value = $text($param)) {
                $parts[] = $param.'='.$value;
            }
        }

        return ['pgsql:'.implode(';', $parts), $text('user'), $text('password')];
    }
}
