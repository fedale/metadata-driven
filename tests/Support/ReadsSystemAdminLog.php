<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Monolog\Handler\TestHandler;
use Monolog\LogRecord;

/**
 * The lines of the system admins' log the current kernel recorded (the tests' `test` handler,
 * config/packages/monolog.yaml). A browser boots a new kernel on its next request: read them
 * before it.
 */
trait ReadsSystemAdminLog
{
    /**
     * @return list<LogRecord>
     */
    private static function systemAdminLines(string $action): array
    {
        $handler = self::getContainer()->get('monolog.handler.system_admin');
        self::assertInstanceOf(TestHandler::class, $handler);

        return array_values(array_filter($handler->getRecords(), static fn (LogRecord $r): bool => $action === $r->context['action']));
    }

    private static function systemAdminLine(string $action): LogRecord
    {
        $lines = self::systemAdminLines($action);
        self::assertCount(1, $lines, \sprintf('One "%s" line in the system admins\' log.', $action));

        return $lines[0];
    }
}
