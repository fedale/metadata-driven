<?php

declare(strict_types=1);

namespace App\Module\Record\Application\Activity;

use App\Module\Record\Contract\RecordActorLabelInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The history's actors by name (RecordActorLabelInterface): the first provider that knows the
 * identifier names it; none does, it is shown as it is (a member's email, an application's name).
 * Each identifier asked once per request: a history page repeats its actors.
 */
final class RecordActors implements ResetInterface
{
    /** @var array<string, string> identifier => label, for this request */
    private array $labels = [];

    /**
     * @param iterable<RecordActorLabelInterface> $providers
     */
    public function __construct(
        #[AutowireIterator(RecordActorLabelInterface::TAG)]
        private readonly iterable $providers,
    ) {
    }

    public function label(?string $actor): ?string
    {
        if (null === $actor) {
            return null;
        }
        if (isset($this->labels[$actor])) {
            return $this->labels[$actor];
        }
        foreach ($this->providers as $provider) {
            $label = $provider->label($actor);
            if (null !== $label) {
                return $this->labels[$actor] = $label;
            }
        }

        return $this->labels[$actor] = $actor;
    }

    public function reset(): void
    {
        $this->labels = [];
    }
}
