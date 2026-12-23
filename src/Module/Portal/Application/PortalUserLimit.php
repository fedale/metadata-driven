<?php

declare(strict_types=1);

namespace App\Module\Portal\Application;

use App\Module\Portal\Domain\Repository\PortalIdentityRepository;
use App\Shared\Workspace\CurrentWorkspace;
use App\Shared\Workspace\Plans;
use App\Shared\Workspace\Workspaces;

/**
 * The portal users the workspace's plan allows (portal_users in config/packages/plans.yaml):
 * every portal identity counted, invited, active or deactivated, every portal object's together.
 * A deactivated one keeps its place: it may be activated again. Removing an access frees one.
 *
 * Checked before an identity is made (an access given, a sign-up confirmed): two made at the very
 * same time may pass it by one.
 */
final readonly class PortalUserLimit
{
    public function __construct(
        private PortalIdentityRepository $identities,
        private Plans $plans,
        private Workspaces $workspaces,
        private CurrentWorkspace $workspace,
    ) {
    }

    /**
     * @return array{used: int, limit: int|null}
     */
    public function usage(): array
    {
        $limit = $this->limit();

        return ['used' => $this->identities->count(), 'limit' => $limit];
    }

    public function isFull(): bool
    {
        $limit = $this->limit();

        return null !== $limit && $this->identities->count() >= $limit;
    }

    private function limit(): ?int
    {
        $workspace = $this->workspaces->byId($this->workspace->id()) ?? throw new \LogicException('The current workspace is not in the registry.');

        return $this->plans->of($workspace)->portalUsers;
    }
}
