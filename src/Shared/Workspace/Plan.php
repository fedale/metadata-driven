<?php

declare(strict_types=1);

namespace App\Shared\Workspace;

/**
 * A plan a workspace may be on (config/packages/plans.yaml): what it allows.
 */
final readonly class Plan
{
    public function __construct(
        public string $name,
        public string $label,
        /** The workflow steps a workspace may run in a calendar month; null for no limit. */
        public ?int $workflowStepsPerMonth,
        /** The emails its workflows may send in a calendar month, one per recipient; null for no limit. */
        public ?int $emailsPerMonth = null,
        /**
         * The tokens the assistant in the application may use in a calendar month, for all the
         * workspace's members, read and written (docs/assistant.md); null for no limit.
         */
        public ?int $assistantTokensPerMonth = null,
        /**
         * The portal users the workspace may have, every portal object's together (docs/portal.md):
         * its portal identities, invited, active or deactivated; null for no limit. Apart from the
         * members, whom no plan counts.
         */
        public ?int $portalUsers = null,
    ) {
    }
}
