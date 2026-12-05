<?php

declare(strict_types=1);

namespace App\Module\Record\Application\Activity;

use App\Module\Metadata\Contract\Event\ObjectDefinitionPurged;
use App\Module\Record\Domain\Repository\RecordActivityLog;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * An object purged (metadata:purge) takes the activity of its records with it, in the purge's
 * transaction: its records are gone for good.
 */
final class ForgetPurgedObjectsActivity
{
    public function __construct(private readonly RecordActivityLog $log)
    {
    }

    #[AsEventListener]
    public function __invoke(ObjectDefinitionPurged $event): void
    {
        $this->log->deleteForObject($event->object->id);
    }
}
