<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\SystemLog;

use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Logs the commands that fail, in the place of Symfony's own listener (services.yaml), which
 * writes the line as it was typed: a password given to user:create went to the log with it.
 */
#[WithMonologChannel('console')]
final class ConsoleErrorListener implements EventSubscriberInterface
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ConsoleEvents::ERROR => ['onConsoleError', -128],
            ConsoleEvents::TERMINATE => ['onConsoleTerminate', -128],
        ];
    }

    public function onConsoleError(ConsoleErrorEvent $event): void
    {
        $error = $event->getError();
        $this->logger->critical('Error thrown while running command "{command}". Message: "{message}"', [
            'exception' => $error,
            'message' => $error->getMessage(),
        ] + self::given($event));
    }

    public function onConsoleTerminate(ConsoleTerminateEvent $event): void
    {
        if (0 !== $event->getExitCode()) {
            $this->logger->debug('Command "{command}" exited with code "{code}"', ['code' => $event->getExitCode()] + self::given($event));
        }
    }

    /**
     * @return array{command: string, input: array<string, mixed>}
     */
    private static function given(ConsoleEvent $event): array
    {
        $command = $event->getCommand();

        return [
            // None when no command has the name typed: the error's message says it.
            'command' => $command?->getName() ?? '',
            'input' => null === $command ? [] : GivenInput::of($command, $event->getInput()),
        ];
    }
}
