<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Workspace;

use Fedale\RbacBundle\Contract\AssignmentStorageInterface;
use Fedale\RbacBundle\Contract\TenantContextInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;

/**
 * The roles and permissions assigned in the current workspace; none with no workspace selected
 * (see {@see WorkspaceItemStorage}).
 */
#[AsDecorator(AssignmentStorageInterface::class)]
final readonly class WorkspaceAssignmentStorage implements AssignmentStorageInterface
{
    public function __construct(
        private AssignmentStorageInterface $inner,
        private ConnectionCurrentWorkspace $current,
    ) {
    }

    public function getAssignments(string $userIdentifier, string $tenantId = TenantContextInterface::GLOBAL): array
    {
        return $this->current->isSelected() ? $this->inner->getAssignments($userIdentifier, $tenantId) : [];
    }
}
