<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\Session;

use App\Shared\Infrastructure\Session\Console\CollectPhpSessionsConsoleCommand;
use App\Shared\Infrastructure\Session\SessionHandlerFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\RedisSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\StrictSessionHandler;

/**
 * Where PHP keeps the sessions (SESSION_DSN): each storage writes, reads and destroys one. The tests
 * themselves keep their sessions in a mock storage (framework.yaml), so the handlers are made here.
 *
 * The database's sessions are written on a connection of their own, outside the test's transaction:
 * each test removes what it wrote.
 */
final class SessionHandlerFactoryTest extends KernelTestCase
{
    private const string ID = 'sessionhandlerfactorytest0000000';

    protected function setUp(): void
    {
        self::bootKernel();
    }

    /**
     * PHP's own files handler, which works inside a session PHP started only: its kind is checked,
     * not a round trip.
     */
    public function testFilesByDefault(): void
    {
        self::assertSame('file://', $_SERVER['SESSION_DSN'] ?? $_ENV['SESSION_DSN'] ?? 'file://', 'The default of services.yaml, unless the environment says otherwise.');
        self::assertInstanceOf(StrictSessionHandler::class, $this->factory()->create('file://'));
        self::assertInstanceOf(StrictSessionHandler::class, $this->factory()->create('file:///tmp/sessions'));
    }

    public function testThePostgresDatabase(): void
    {
        $handler = $this->factory()->create(SessionHandlerFactory::POSTGRES);

        self::assertInstanceOf(PdoSessionHandler::class, $handler);
        $this->roundTrip($handler);
    }

    public function testRedis(): void
    {
        $handler = $this->factory()->create(self::redisDsn());

        self::assertInstanceOf(RedisSessionHandler::class, $handler);
        $this->roundTrip($handler);
    }

    public function testTheDatabasesConnectionKeepsItsTlsSettings(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('getParams')->willReturn([
            'host' => 'db.example.com', 'port' => 5432, 'dbname' => 'app', 'user' => 'app', 'password' => 'secret',
            'sslmode' => 'verify-full', 'sslrootcert' => '/etc/ssl/db-ca.pem', 'charset' => 'utf8', 'serverVersion' => '17',
        ]);

        self::assertSame(
            ['pgsql:host=db.example.com;port=5432;dbname=app;sslmode=verify-full;sslrootcert=/etc/ssl/db-ca.pem', 'app', 'secret'],
            (new SessionHandlerFactory($connection, 'md:sess:'))->postgresConnection(),
        );
    }

    public function testAnEmptyDsnIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->factory()->create('');
    }

    public function testTheCollectorDeletesTheExpiredSessionsOfTheDatabase(): void
    {
        $handler = $this->factory()->create(SessionHandlerFactory::POSTGRES);
        self::assertInstanceOf(PdoSessionHandler::class, $handler);
        $handler->open('', 'PHPSESSID');
        $handler->write(self::ID, 'live');
        $handler->write('expired'.substr(self::ID, 7), 'gone');
        $handler->close();
        $this->sql('UPDATE core.session SET sess_lifetime = ? WHERE sess_id = ?', [time() - 10, 'expired'.substr(self::ID, 7)]);

        try {
            $output = new BufferedOutput();
            $status = (new CollectPhpSessionsConsoleCommand($handler))(new SymfonyStyle(new ArrayInput([]), $output));

            self::assertSame(Command::SUCCESS, $status);
            self::assertSame([self::ID], $this->sql('SELECT sess_id FROM core.session WHERE sess_id IN (?, ?)', [self::ID, 'expired'.substr(self::ID, 7)]));
        } finally {
            $this->sql('DELETE FROM core.session WHERE sess_id IN (?, ?)', [self::ID, 'expired'.substr(self::ID, 7)]);
        }

        // Kept elsewhere, the sessions are not the command's.
        $output = new BufferedOutput();
        (new CollectPhpSessionsConsoleCommand($this->factory()->create('file://')))(new SymfonyStyle(new ArrayInput([]), $output));
        self::assertStringContainsString('not kept in the database', $output->fetch());
    }

    private function roundTrip(\SessionHandlerInterface $handler): void
    {
        $handler->open('', 'PHPSESSID');
        try {
            self::assertTrue($handler->write(self::ID, 'a session'));
            $handler->close();

            $handler->open('', 'PHPSESSID');
            self::assertSame('a session', $handler->read(self::ID));
        } finally {
            $handler->destroy(self::ID);
            $handler->close();
        }
        $handler->open('', 'PHPSESSID');
        self::assertSame('', $handler->read(self::ID));
        $handler->close();
    }

    /**
     * Statements on a connection of their own, like the handler's: the test's connection is in a
     * transaction that cannot see what the handler committed.
     *
     * @param list<int|string> $parameters
     *
     * @return list<mixed>
     */
    private function sql(string $sql, array $parameters): array
    {
        [$dsn, $user, $password] = $this->factory()->postgresConnection();
        $pdo = new \PDO($dsn, $user, $password);
        $statement = $pdo->prepare($sql);
        $statement->execute($parameters);

        return str_starts_with($sql, 'SELECT') ? array_values($statement->fetchAll(\PDO::FETCH_COLUMN)) : [];
    }

    private function factory(): SessionHandlerFactory
    {
        return self::getContainer()->get(SessionHandlerFactory::class);
    }

    private static function redisDsn(): string
    {
        $dsn = $_SERVER['REDIS_URL'] ?? $_ENV['REDIS_URL'] ?? getenv('REDIS_URL');

        return \is_string($dsn) && '' !== $dsn ? $dsn : 'redis://127.0.0.1:6379';
    }
}
