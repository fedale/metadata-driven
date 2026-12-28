<?php

declare(strict_types=1);

namespace App\Module\Realtime\Application;

use App\Module\Realtime\Contract\RealtimeInterface;
use App\Module\Realtime\Contract\RealtimeSignal;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Keeps the signals until the work that raised them has ended, then sends them: after the
 * response, which waits for no hub, and by the request itself, not by the queue, where a long
 * import would hold them.
 */
#[AsAlias(RealtimeInterface::class)]
final class Realtime implements RealtimeInterface, ResetInterface
{
    /** The members told by one request to the hub. */
    private const int AT_ONCE = 100;

    /** @var array<string, array<string, true>> the signal, as JSON => the topics it goes to */
    private array $waiting = [];

    public function __construct(
        private readonly RealtimeHub $hub,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->hub->isSet();
    }

    public function signal(array $userIds, RealtimeSignal $signal, array $data = []): void
    {
        if (!$this->hub->isSet()) {
            return;
        }
        $json = json_encode(['kind' => $signal->value] + $data, \JSON_THROW_ON_ERROR);
        foreach ($userIds as $userId) {
            // The topic now: the workspace may be another one, or none, by the time it is sent.
            $this->waiting[$json][$this->hub->topic($userId)] = true;
        }
    }

    #[AsEventListener(event: KernelEvents::TERMINATE)]
    #[AsEventListener(event: ConsoleEvents::TERMINATE)]
    #[AsEventListener(event: WorkerMessageHandledEvent::class)]
    #[AsEventListener(event: WorkerMessageFailedEvent::class)]
    public function send(): void
    {
        $waiting = $this->waiting;
        $this->waiting = [];
        try {
            foreach ($waiting as $json => $topics) {
                foreach (array_chunk(array_keys($topics), self::AT_ONCE) as $some) {
                    $this->hub->publish($some, $json);
                }
            }
        } catch (\Throwable $e) {
            // The others would fail too. The pages find out by themselves, within the minute.
            // An error: the log of production drops a warning on its own.
            $this->logger->error('The open pages were not told of a change: {reason}', ['reason' => ($e->getPrevious() ?? $e)->getMessage(), 'exception' => $e]);
        }
    }

    public function reset(): void
    {
        $this->waiting = [];
    }
}
