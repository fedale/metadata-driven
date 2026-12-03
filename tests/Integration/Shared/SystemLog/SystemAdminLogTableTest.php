<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\SystemLog;

use App\Shared\SystemLog\SystemAdminLog;
use App\Shared\SystemLog\SystemAdminOutcome;
use App\Shared\Workspace\Workspace;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The system admins' log in core.system_admin_log, through Monolog (system-admin-log-plan.md,
 * phase 1).
 */
final class SystemAdminLogTableTest extends KernelTestCase
{
    public function testALineReachesTheTableWithItsWorkspaceAndMaps(): void
    {
        $workspace = new Workspace('f3b0c2a4-0000-4000-8000-000000000001', 'acme', 'Acme', 99, 'ws_acme', 'ws_acme_rbac', true);

        self::getContainer()->get(SystemAdminLog::class)->record('workspace.deleted', $workspace, ['email' => 'anna@example.com'], SystemAdminOutcome::Refused, ['reason' => 'default']);

        $row = $this->connection()->fetchAssociative('SELECT * FROM core.system_admin_log ORDER BY id DESC LIMIT 1');
        self::assertIsArray($row);
        self::assertSame('cli', $row['actor']);
        self::assertSame('workspace.deleted', $row['action']);
        self::assertSame('refused', $row['outcome']);
        self::assertSame('f3b0c2a4-0000-4000-8000-000000000001', $row['workspace_id']);
        // Kept by slug too: a deleted workspace's lines still say which one it was.
        self::assertSame('acme', $row['workspace_slug']);
        self::assertIsString($row['subject']);
        self::assertIsString($row['details']);
        self::assertIsString($row['source']);
        self::assertSame(['email' => 'anna@example.com'], json_decode($row['subject'], true));
        self::assertSame(['reason' => 'default'], json_decode($row['details'], true));
        self::assertArrayHasKey('osUser', (array) json_decode($row['source'], true));
    }

    public function testTheCollectorDeletesTheLinesPastTheirDays(): void
    {
        $log = self::getContainer()->get(SystemAdminLog::class);
        $log->record('index.added', subject: ['name' => 'old']);
        $log->record('index.added', subject: ['name' => 'recent']);
        $this->connection()->executeStatement("UPDATE core.system_admin_log SET at = now() - INTERVAL '366 days' WHERE subject->>'name' = 'old'");

        $tester = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('system-log:gc'));
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('1 line(s) of the system admins\' log older than 365 days deleted.', $tester->getDisplay());

        self::assertSame(['recent'], $this->connection()->fetchFirstColumn("SELECT subject->>'name' FROM core.system_admin_log WHERE action = 'index.added'"));
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
