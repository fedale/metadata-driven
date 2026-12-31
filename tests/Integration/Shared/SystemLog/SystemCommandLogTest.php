<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\SystemLog;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The runs of the commands marked #[SystemCommand], in the system admins' log
 * (system-admin-log-plan.md, phase 2).
 */
final class SystemCommandLogTest extends KernelTestCase
{
    public function testASystemCommandIsRecordedWithWhatItWasGiven(): void
    {
        self::assertSame(0, $this->console(['command' => 'setting:set', 'key' => 'app.greeting', 'value' => 'Hello', '--tenant' => '0']));

        $record = $this->only('command.setting:set');
        self::assertSame('cli', $record->context['actor']);
        self::assertSame('done', $record->context['outcome']);
        self::assertSame(['key' => 'app.greeting', 'value' => 'Hello', '--tenant' => '0'], $record->context['details']);
    }

    public function testASecretSettingsValueIsMasked(): void
    {
        $this->console(['command' => 'setting:set', 'key' => 'mail.smtp_password', 'value' => 'hunter2', '--tenant' => '0']);

        $details = $this->only('command.setting:set')->context['details'];
        self::assertIsArray($details);
        self::assertSame('***', $details['value']);
        self::assertSame('mail.smtp_password', $details['key']);
    }

    public function testTheExitCodeGivesTheOutcome(): void
    {
        $this->console(['command' => 'setting:set', 'key' => 'app.count', 'value' => 'many', '--type' => 'int', '--tenant' => '0']);
        self::assertSame('refused', $this->only('command.setting:set')->context['outcome'], 'An invalid input is a refusal.');

        $this->console(['command' => 'workspace:rename', 'slug' => 'nowhere', 'name' => 'Nowhere']);
        self::assertContains($this->only('command.workspace:rename')->context['outcome'], ['refused', 'failed']);
    }

    public function testAFailedCommandsPasswordIsNotInTheApplicationsLog(): void
    {
        $handler = new TestHandler();
        $logger = self::getContainer()->get('monolog.logger.console');
        self::assertInstanceOf(Logger::class, $logger);
        $logger->pushHandler($handler);

        // Refused by the command; then an option it doesn't have, which throws; one mistyped.
        $line = ['bin/console', 'user:password', 'nobody@example.com', '--password=correct horse battery'];
        foreach ([$line, [...$line, '--nothing'], ['bin/console', 'user:password', 'nobody@example.com', '--pasword=correct horse battery']] as $argv) {
            $application = new Application(self::$kernel ?? self::bootKernel());
            $application->setAutoExit(false);
            $application->run(new ArgvInput($argv), new BufferedOutput());
        }

        self::assertTrue($handler->hasCriticalThatContains('Error thrown while running command'));
        self::assertTrue($handler->hasDebugThatContains('exited with code'));
        foreach ($handler->getRecords() as $record) {
            self::assertSame('user:password', $record->context['command']);
            self::assertStringNotContainsString('correct horse', (string) json_encode([$record->message, $record->context]));
        }
        self::assertSame(['email' => 'nobody@example.com', '--password' => '***'], $handler->getRecords()[0]->context['input']);
    }

    public function testACommandThatOnlyReadsIsNotRecorded(): void
    {
        $this->console(['command' => 'workspace:list']);

        self::assertSame([], $this->records('command.workspace:list'));
    }

    /**
     * Through the application, which dispatches the console events (a CommandTester does not).
     *
     * @param array<string, string> $input
     */
    private function console(array $input): int
    {
        $application = new Application(self::$kernel ?? self::bootKernel());
        $application->setAutoExit(false);
        $application->setCatchExceptions(true);

        return $application->run(new ArrayInput($input + ['--no-interaction' => true]), new BufferedOutput());
    }

    private function only(string $action): LogRecord
    {
        $records = $this->records($action);
        self::assertCount(1, $records);

        return $records[0];
    }

    /**
     * @return list<LogRecord>
     */
    private function records(string $action): array
    {
        $handler = self::getContainer()->get('monolog.handler.system_admin');
        self::assertInstanceOf(TestHandler::class, $handler);

        return array_values(array_filter($handler->getRecords(), static fn (LogRecord $r): bool => $action === $r->context['action']));
    }
}
