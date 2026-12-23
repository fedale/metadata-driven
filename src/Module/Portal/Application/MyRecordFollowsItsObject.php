<?php

declare(strict_types=1);

namespace App\Module\Portal\Application;

use App\Module\Access\Contract\Policy\RecordPoliciesInterface;
use App\Module\Portal\Contract\Event\PortalObjectRenamed;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * A portal object renamed renames its variable, $MY_RECORD.<object>, in the roles' conditions,
 * validations and presets: left with the old name, a condition such as
 * customer = $MY_RECORD.customer would name a variable no longer defined and give the portal's
 * users nothing (it fails closed, but every portal role would stop working). In the rename's
 * transaction, as the event is dispatched.
 */
#[AsEventListener]
final readonly class MyRecordFollowsItsObject
{
    public function __construct(
        private RecordPoliciesInterface $policies,
        private PortalUserVariables $variables,
    ) {
    }

    public function __invoke(PortalObjectRenamed $event): void
    {
        $this->policies->renameVariable(PortalUserVariables::PREFIX.$event->object, PortalUserVariables::PREFIX.$event->newName);
        // The variables listed for the request still name the old object.
        $this->variables->reset();
    }
}
