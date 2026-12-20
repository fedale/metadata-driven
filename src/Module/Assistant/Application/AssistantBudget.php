<?php

declare(strict_types=1);

namespace App\Module\Assistant\Application;

use App\Module\Assistant\Domain\UsageStore;
use App\Shared\Workspace\CurrentWorkspace;
use App\Shared\Workspace\Plans;
use App\Shared\Workspace\Workspaces;

/**
 * The tokens the workspace's plan lets the assistant use this calendar month
 * (assistant_tokens_per_month in config/packages/plans.yaml), and those used: every token of a
 * request, read (cached ones too) and written, counted once its reply is in.
 */
final readonly class AssistantBudget
{
    public function __construct(
        private UsageStore $usage,
        private Plans $plans,
        private Workspaces $workspaces,
        private CurrentWorkspace $workspace,
    ) {
    }

    /**
     * @return array{plan: string, used: int, limit: int|null}
     */
    public function thisMonth(): array
    {
        $workspace = $this->workspaces->byId($this->workspace->id()) ?? throw new \LogicException('The current workspace is not in the registry.');
        $plan = $this->plans->of($workspace);

        return ['plan' => $plan->label, 'used' => $this->usage->thisMonth(), 'limit' => $plan->assistantTokensPerMonth];
    }

    public function exhausted(): bool
    {
        $month = $this->thisMonth();

        return null !== $month['limit'] && $month['used'] >= $month['limit'];
    }

    public function count(int $tokens): void
    {
        $this->usage->count($tokens);
    }
}
