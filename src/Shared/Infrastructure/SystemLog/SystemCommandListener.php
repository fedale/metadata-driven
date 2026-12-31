<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\SystemLog;

use App\Shared\SystemLog\SystemAdminLog;
use App\Shared\SystemLog\SystemAdminOutcome;
use App\Shared\SystemLog\SystemCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LazyCommand;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Records every run of a command marked #[SystemCommand] in the system admins' log, as
 * "command.<name>", with the arguments and options it was given (a secret's value masked, see
 * GivenInput) and its outcome from the exit code: 0 done, 2 (invalid input) refused, any other
 * failed. Its actor is "cli", with the shell's user (MonologSystemAdminLog).
 */
#[AsEventListener(event: ConsoleEvents::TERMINATE)]
final class SystemCommandListener
{
    public function __construct(private readonly SystemAdminLog $log)
    {
    }

    public function __invoke(ConsoleTerminateEvent $event): void
    {
        $command = $event->getCommand();
        if (null === $command || !self::isSystemCommand($command)) {
            return;
        }

        $this->log->record(
            'command.'.$command->getName(),
            outcome: match ($event->getExitCode()) {
                Command::SUCCESS => SystemAdminOutcome::Done,
                Command::INVALID => SystemAdminOutcome::Refused,
                default => SystemAdminOutcome::Failed,
            },
            details: GivenInput::of($command, $event->getInput()),
        );
    }

    private static function isSystemCommand(Command $command): bool
    {
        if ($command instanceof LazyCommand) {
            $command = $command->getCommand();
        }
        // An invokable command (#[AsCommand] on a class with __invoke) is wrapped: its code is the
        // object, or a closure bound to it.
        $code = $command->getCode();
        $target = $command;
        if ($code instanceof \Closure) {
            $target = (new \ReflectionFunction($code))->getClosureThis() ?? $command;
        } elseif (\is_object($code)) {
            $target = $code;
        } elseif (\is_array($code) && \is_object($code[0])) {
            $target = $code[0];
        }

        return [] !== (new \ReflectionClass($target))->getAttributes(SystemCommand::class);
    }
}
