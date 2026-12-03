<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\SystemLog;

use App\Shared\Infrastructure\SystemLog\MonologSystemAdminLog;
use App\Shared\SystemLog\SystemAdminOutcome;
use App\Shared\Workspace\Workspace;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class MonologSystemAdminLogTest extends TestCase
{
    private TestHandler $handler;
    private RequestStack $requests;
    private TokenStorage $tokens;
    private MonologSystemAdminLog $log;

    protected function setUp(): void
    {
        $this->handler = new TestHandler();
        $this->requests = new RequestStack();
        $this->tokens = new TokenStorage();
        $this->log = new MonologSystemAdminLog(new Logger('system_admin', [$this->handler]), $this->requests, $this->tokens);
    }

    public function testARequestIsRecordedWithTheSignedInSystemAdminAndTheirAddress(): void
    {
        $this->requests->push(Request::create('/console/workspaces/acme/rename', 'POST', server: ['REMOTE_ADDR' => '203.0.113.7', 'HTTP_USER_AGENT' => 'Firefox']));
        $this->tokens->setToken(new UsernamePasswordToken(new InMemoryUser('olga@example.com', null), 'console'));

        $this->log->record('workspace.renamed', $this->workspace(), details: ['name' => 'Acme Corp']);

        $record = $this->handler->getRecords()[0];
        self::assertSame(Level::Notice, $record->level);
        self::assertSame('olga@example.com', $record->context['actor']);
        self::assertSame('workspace.renamed', $record->context['action']);
        self::assertSame('done', $record->context['outcome']);
        self::assertSame(['id' => 'f3b0c2a4-0000-4000-8000-000000000001', 'slug' => 'acme'], $record->context['workspace']);
        self::assertSame(['name' => 'Acme Corp'], $record->context['details']);
        self::assertSame(['ip' => '203.0.113.7', 'userAgent' => 'Firefox'], $record->context['source']);
    }

    public function testACommandIsRecordedAsTheShellsUser(): void
    {
        $this->log->record('index.removed', subject: ['name' => 'community']);

        $record = $this->handler->getRecords()[0];
        self::assertSame('cli', $record->context['actor']);
        self::assertNull($record->context['workspace']);
        self::assertSame(['name' => 'community'], $record->context['subject']);
        $source = $record->context['source'];
        self::assertIsArray($source);
        self::assertArrayHasKey('osUser', $source);
        self::assertArrayHasKey('host', $source);
    }

    public function testARefusalIsAWarning(): void
    {
        $this->log->record('workspace.deleted', $this->workspace(), outcome: SystemAdminOutcome::Refused);

        $record = $this->handler->getRecords()[0];
        self::assertSame(Level::Warning, $record->level);
        self::assertSame('refused', $record->context['outcome']);
        self::assertSame(' on acme', $record->context['onWorkspace']);
    }

    private function workspace(): Workspace
    {
        return new Workspace('f3b0c2a4-0000-4000-8000-000000000001', 'acme', 'Acme', 2, 'ws_acme', 'ws_acme_rbac', true);
    }
}
