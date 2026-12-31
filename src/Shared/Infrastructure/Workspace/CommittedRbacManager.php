<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Workspace;

use App\Shared\Transaction\TransactionRunner;
use Fedale\RbacBundle\Cache\CacheKeys;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Fedale\RbacBundle\Contract\TenantContextInterface;
use Fedale\RbacBundle\Enum\AuthItemType;
use Fedale\RbacBundle\FedaleRbacBundle;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Clears fedale/rbac-bundle's cache again once the transaction is over.
 *
 * The bundle clears it at each write, which is too soon inside a transaction: until the commit,
 * another request (the progress of a package's install asks every second) reads the roles as they
 * were and caches them again, for good. So a role installed was in no list, and one uninstalled
 * was still given.
 */
#[AsDecorator(RbacManagerInterface::class)]
final class CommittedRbacManager implements RbacManagerInterface, ResetInterface
{
    /** @var array<string, true> the keys to clear when the open transaction is over */
    private array $pending = [];

    public function __construct(
        private readonly RbacManagerInterface $inner,
        private readonly TransactionRunner $transactions,
        private readonly TenantContextInterface $tenants,
        #[Target('rbac.cache')]
        private readonly CacheItemPoolInterface $cache,
        /** @var iterable<ResetInterface> the graphs held in memory */
        #[AutowireIterator(FedaleRbacBundle::MEMO_TAG)]
        private readonly iterable $memos,
    ) {
    }

    public function addItem(string $name, AuthItemType $type, ?string $description = null, ?string $ruleName = null): void
    {
        $this->inner->addItem($name, $type, $description, $ruleName);
        $this->clearWhenDone($this->graphKey());
    }

    public function removeItem(string $name): void
    {
        $this->inner->removeItem($name);
        $this->clearWhenDone($this->graphKey());
    }

    public function renameItem(string $name, string $newName): void
    {
        $this->inner->renameItem($name, $newName);
        $this->clearWhenDone($this->graphKey());
    }

    public function describeItem(string $name, ?string $description): void
    {
        $this->inner->describeItem($name, $description);
        $this->clearWhenDone($this->graphKey());
    }

    public function addChild(string $parent, string $child): void
    {
        $this->inner->addChild($parent, $child);
        $this->clearWhenDone($this->graphKey());
    }

    public function removeChild(string $parent, string $child): void
    {
        $this->inner->removeChild($parent, $child);
        $this->clearWhenDone($this->graphKey());
    }

    /** The assignments are not in the cache: they are read at each request. */
    public function assign(string $userId, string $item, string $tenantId = TenantContextInterface::GLOBAL): void
    {
        $this->inner->assign($userId, $item, $tenantId);
    }

    public function revoke(string $userId, string $item, string $tenantId = TenantContextInterface::GLOBAL): void
    {
        $this->inner->revoke($userId, $item, $tenantId);
    }

    public function addRule(string $name, ?string $serviceId = null, ?string $expression = null): void
    {
        $this->inner->addRule($name, $serviceId, $expression);
        $this->clearWhenDone($this->ruleKey($name));
    }

    public function removeRule(string $name): void
    {
        $this->inner->removeRule($name);
        $this->clearWhenDone($this->ruleKey($name), $this->graphKey());
    }

    public function reset(): void
    {
        $this->pending = [];
    }

    private function graphKey(): string
    {
        return CacheKeys::items($this->tenants->getTenantId());
    }

    private function ruleKey(string $name): string
    {
        return CacheKeys::rule($name, $this->tenants->getTenantId());
    }

    private function clearWhenDone(string ...$keys): void
    {
        $first = [] === $this->pending;
        $this->pending += array_fill_keys($keys, true);
        if ($first) {
            // Rolled back or not: what is cleared needlessly is only read again.
            $this->transactions->whenDone(function (): void {
                $keys = array_keys($this->pending);
                $this->pending = [];
                $this->cache->deleteItems($keys);
                foreach ($this->memos as $memo) {
                    $memo->reset();
                }
            });
        }
    }
}
