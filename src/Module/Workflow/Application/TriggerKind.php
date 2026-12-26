<?php

declare(strict_types=1);

namespace App\Module\Workflow\Application;

use App\Module\Workflow\Application\Definition\TriggerEvent;

/**
 * The cards a trigger is chosen from, on the page of a new workflow and in the visual editor: a
 * workspace's, or the console's, one for each event of the platform. Every event has its card.
 */
enum TriggerKind: string
{
    /** The only one with a choice of events. */
    case Record = 'record';
    case Webhook = 'webhook';
    case Schedule = 'schedule';
    case Called = 'called';
    case Manual = 'manual';
    case WorkspaceCreated = 'workspace_created';
    case MemberAdded = 'member_added';
    case UserCreated = 'user_created';

    /**
     * @return list<self>
     */
    public static function offered(bool $console): array
    {
        return array_values(array_filter(self::cases(), static fn (self $kind): bool => $console === $kind->events()[0]->isPlatform()));
    }

    public static function of(TriggerEvent $event): self
    {
        return self::tryFrom($event->value) ?? self::Record;
    }

    /**
     * @return non-empty-list<TriggerEvent> the first one when the card is chosen
     */
    public function events(): array
    {
        return self::Record === $this
            ? [TriggerEvent::Created, TriggerEvent::Updated, TriggerEvent::CreatedOrUpdated, TriggerEvent::Deleted, TriggerEvent::Transitioned]
            : [TriggerEvent::from($this->value)];
    }

    /**
     * The first draft of a workflow made from the card: its trigger, to complete, and no step yet.
     */
    public function starter(): string
    {
        return \sprintf("trigger: { on: %s%s }\nsteps: []\n", $this->events()[0]->value, self::Record === $this ? ', when: after' : '');
    }
}
