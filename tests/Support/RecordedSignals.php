<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Module\Realtime\Contract\RealtimeInterface;
use App\Module\Realtime\Contract\RealtimeSignal;

/**
 * A hub that keeps what it is told: put in place of RealtimeInterface in the container.
 */
final class RecordedSignals implements RealtimeInterface
{
    /** @var list<array{to: list<string>, signal: RealtimeSignal, data: array<string, string|int>}> */
    private array $signals = [];

    public function isAvailable(): bool
    {
        return true;
    }

    public function signal(array $userIds, RealtimeSignal $signal, array $data = []): void
    {
        sort($userIds);
        $this->signals[] = ['to' => $userIds, 'signal' => $signal, 'data' => $data];
    }

    /** What the container calls on Realtime, whose place this takes: nothing waits here. */
    public function send(): void
    {
    }

    public function reset(): void
    {
    }

    /**
     * @return list<array{to: list<string>, signal: RealtimeSignal, data: array<string, string|int>}> since the last time
     */
    public function take(): array
    {
        $signals = $this->signals;
        $this->signals = [];

        return $signals;
    }
}
