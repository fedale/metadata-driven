<?php

declare(strict_types=1);

namespace App\Module\Record\Infrastructure\Console;

use App\Module\Record\Application\Activity\RecordActivityScope;
use App\Module\Record\Contract\Dto\RecordActivityPath;
use App\Module\Record\Contract\Dto\RecordActivitySource;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * The records written by a console command are the command's, named by its name: unless an
 * inner source names them better (an import, a package, a workflow's run in the worker).
 */
final class RecordActivityOfCommands
{
    /** @var list<int> the depths to go back to, one per command running */
    private array $depths = [];

    public function __construct(private readonly RecordActivityScope $sources)
    {
    }

    #[AsEventListener(ConsoleEvents::COMMAND)]
    public function onCommand(ConsoleCommandEvent $event): void
    {
        $this->depths[] = $this->sources->push(new RecordActivitySource(RecordActivityPath::Command, null, $event->getCommand()?->getName()));
    }

    #[AsEventListener(ConsoleEvents::TERMINATE)]
    public function onTerminate(ConsoleTerminateEvent $event): void
    {
        $depth = array_pop($this->depths);
        if (null !== $depth) {
            $this->sources->pop($depth);
        }
    }
}
