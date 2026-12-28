<?php

declare(strict_types=1);

namespace App\Module\Workflow\Application\Reference;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Messaging\Contract\Dto\Reference;
use App\Module\Messaging\Contract\ReferenceKind;
use App\Module\Messaging\Contract\ReferenceProviderInterface;
use App\Module\Workflow\Domain\Repository\WorkflowRepository;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The workflows a message names, for whoever manages them, whom it leads to their page, and for
 * whoever may run them.
 */
final readonly class WorkflowReferences implements ReferenceProviderInterface
{
    public function __construct(
        private WorkflowRepository $workflows,
        private AccessCheckerInterface $access,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function kind(): ReferenceKind
    {
        return ReferenceKind::Workflow;
    }

    public function search(string $term, int $limit, ?string $within = null): array
    {
        return \array_slice(array_values(array_filter($this->all(), static fn (Reference $workflow): bool => '' === $term || false !== mb_stripos($workflow->name, $term))), 0, $limit);
    }

    public function named(array $ids): array
    {
        return array_intersect_key($this->all(), array_flip($ids));
    }

    /**
     * @return array<string, Reference> by id
     */
    private function all(): array
    {
        $manages = $this->access->canManageWorkflows();
        $all = [];
        foreach ($this->workflows->all() as $workflow) {
            $id = $workflow->getId()->toRfc4122();
            if ($manages || $this->access->holds(Permissions::workflowRun($id))) {
                $all[$id] = new Reference(ReferenceKind::Workflow, $id, $workflow->getName(), url: $manages ? $this->urls->generate('admin_workflow_edit', ['id' => $id]) : null);
            }
        }

        return $all;
    }
}
