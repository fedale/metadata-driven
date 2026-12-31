<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\Workspace;

use App\Module\Access\Contract\WorkspaceRolesInterface;
use App\Shared\Infrastructure\Workspace\CommittedRbacManager;
use App\Shared\Transaction\TransactionRunner;
use Fedale\RbacBundle\Cache\CacheKeys;
use Fedale\RbacBundle\Contract\RbacManagerInterface;
use Fedale\RbacBundle\Contract\TenantContextInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The roles another request caches while a transaction changes them do not outlive it.
 */
final class CommittedRbacManagerTest extends KernelTestCase
{
    public function testTheApplicationWritesThroughIt(): void
    {
        self::assertInstanceOf(CommittedRbacManager::class, self::getContainer()->get(RbacManagerInterface::class));
    }

    public function testWhatIsCachedDuringTheTransactionIsClearedAtItsEnd(): void
    {
        $this->transactions()->run(function (): void {
            $this->transactions()->run(fn () => $this->roles()->createRole('ROLE_ONE', null, []));
            $this->cacheOldRoles();
            $this->roles()->createRole('ROLE_TWO', null, []);
            $this->cacheOldRoles();
        });

        self::assertFalse($this->cache()->hasItem($this->key()));
        self::assertArrayHasKey('ROLE_TWO', $this->roles()->roles());
    }

    public function testARoleDeletedIsNotGivenBackByTheCache(): void
    {
        $this->roles()->createRole('ROLE_ONE', null, []);

        $this->transactions()->run(function (): void {
            $this->roles()->deleteRole('ROLE_ONE');
            $this->cacheOldRoles();
        });

        self::assertFalse($this->cache()->hasItem($this->key()));
        self::assertArrayNotHasKey('ROLE_ONE', $this->roles()->roles());
    }

    public function testATransactionRolledBackLeavesTheNextOneItsClearing(): void
    {
        try {
            $this->transactions()->run(function (): never {
                $this->roles()->createRole('ROLE_ONE', null, []);
                throw new \RuntimeException('Refused.');
            });
        } catch (\RuntimeException) {
        }

        $this->transactions()->run(function (): void {
            $this->roles()->createRole('ROLE_TWO', null, []);
            $this->cacheOldRoles();
        });

        self::assertFalse($this->cache()->hasItem($this->key()));
    }

    /** What another request does, which sees none of the transaction's writes. */
    private function cacheOldRoles(): void
    {
        $this->cache()->save($this->cache()->getItem($this->key())->set(['items' => [], 'children' => [], 'parents' => []]));
    }

    private function key(): string
    {
        return CacheKeys::items(self::getContainer()->get(TenantContextInterface::class)->getTenantId());
    }

    private function cache(): CacheItemPoolInterface
    {
        $cache = self::getContainer()->get('rbac.cache');
        self::assertInstanceOf(CacheItemPoolInterface::class, $cache);

        return $cache;
    }

    private function transactions(): TransactionRunner
    {
        return self::getContainer()->get(TransactionRunner::class);
    }

    private function roles(): WorkspaceRolesInterface
    {
        return self::getContainer()->get(WorkspaceRolesInterface::class);
    }
}
