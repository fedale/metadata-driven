<?php

declare(strict_types=1);

namespace App\Module\Realtime\UI\Twig;

use App\Module\Realtime\Contract\RealtimeInterface;
use Twig\Attribute\AsTwigFunction;

final readonly class RealtimeAvailability
{
    public function __construct(
        private RealtimeInterface $realtime,
    ) {
    }

    #[AsTwigFunction('realtime_available')]
    public function isAvailable(): bool
    {
        return $this->realtime->isAvailable();
    }
}
