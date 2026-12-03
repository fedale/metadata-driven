<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\SystemLog;

use App\Shared\SystemLog\SecretValue;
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
 * SecretValue) and its outcome from the exit code: 0 done, 2 (invalid input) refused, any other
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

        $input = $event->getInput();
        $given = [];
        foreach ($input->getArguments() as $name => $value) {
            if ('command' !== $name && null !== $value && [] !== $value) {
                $given[(string) $name] = $value;
            }
        }
        $definition = $command->getDefinition();
        foreach ($input->getOptions() as $name => $value) {
            // What was typed, not every default.
            if ($definition->hasOption($name) && $definition->getOption($name)->getDefault() !== $value && !\in_array($name, self::GLOBAL_OPTIONS, true)) {
                $given['--'.$name] = $value;
            }
        }

        $this->log->record(
            'command.'.$command->getName(),
            outcome: match ($event->getExitCode()) {
                Command::SUCCESS => SystemAdminOutcome::Done,
                Command::INVALID => SystemAdminOutcome::Refused,
                default => SystemAdminOutcome::Failed,
            },
            details: self::masked($given),
        );
    }

    /** The application's own options, the same for every command. */
    private const array GLOBAL_OPTIONS = ['help', 'silent', 'quiet', 'verbose', 'version', 'ansi', 'no-interaction', 'env', 'no-debug', 'profile'];

    /**
     * A secret's value is masked: an input named like one, and the value of a setting whose
     * key or namespace is (setting:set app.mail_password …). Every other value has the
     * credentials of its URLs masked, the names being only a guess.
     *
     * @param array<string, mixed> $given
     *
     * @return array<string, mixed>
     */
    private static function masked(array $given): array
    {
        $settingNames = array_filter([$given['key'] ?? null, $given['namespace'] ?? null], \is_string(...));
        $secretSetting = SecretValue::isSecret(...$settingNames);
        foreach ($given as $name => $value) {
            $given[$name] = SecretValue::isSecret(ltrim($name, '-')) || ($secretSetting && 'value' === $name)
                ? SecretValue::MASK
                : SecretValue::scrubbed($value);
        }

        return $given;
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
