<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Workspace;

use Fedale\RbacBundle\Contract\RuleStorageInterface;
use Fedale\RbacBundle\Dto\AuthRule;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;

/**
 * The rules of the current workspace's roles and permissions; none with no workspace selected (see
 * {@see WorkspaceItemStorage}).
 */
#[AsDecorator(RuleStorageInterface::class)]
final readonly class WorkspaceRuleStorage implements RuleStorageInterface
{
    public function __construct(
        private RuleStorageInterface $inner,
        private ConnectionCurrentWorkspace $current,
    ) {
    }

    public function getRule(string $name): ?AuthRule
    {
        return $this->current->isSelected() ? $this->inner->getRule($name) : null;
    }
}
