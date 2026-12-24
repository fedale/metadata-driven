<?php

declare(strict_types=1);

namespace App\Module\Metadata\Infrastructure\Cache;

use App\Module\Metadata\Contract\Event\MetadataChanged;
use App\Shared\Database\WorkspaceScope;
use App\Shared\Workspace\WorkspaceSwitched;
use Doctrine\DBAL\Connection;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The part of every metadata cache key that ties a cached item to one workspace of one database and
 * one state of its metadata: the instance's id and the metadata revision, the current workspace's
 * row of core.metadata_state. Each workspace has an instance id of its own, so two workspaces never
 * share a cached item either.
 *
 * Triggers bump the revision in the transaction of every write to the metadata tables, so a
 * change made on one server, or from the console, renews the keys everywhere the database is
 * read, whatever cache each server keeps; and two databases never share a cached item. It is
 * read once per request (one row), and again after a change (MetadataChanged).
 *
 * Read before the item it keys: a change committed in between is then cached under the old
 * key, which no one reads any more, never the old metadata under the new key.
 *
 * Inside a transaction, uncommitted() reads it at each call: see there.
 */
#[AsEventListener(event: MetadataChanged::class, method: 'reset')]
// Kept in memory for one workspace: forgotten when the request switches to another.
#[AsEventListener(event: WorkspaceSwitched::class, method: 'reset')]
final class MetadataRevision implements ResetInterface
{
    private ?string $current = null;

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * "<instance>.<revision>", to append to a cache key.
     */
    public function current(): string
    {
        if (null === $this->current) {
            $state = $this->connection->fetchAssociative(
                \sprintf('SELECT instance, revision FROM core.metadata_state WHERE workspace_id = %s', WorkspaceScope::CURRENT),
            );
            $instance = false === $state ? null : $state['instance'];
            $revision = false === $state ? null : $state['revision'];
            if (!\is_string($instance) || !(\is_int($revision) || \is_string($revision))) {
                throw new \LogicException('core.metadata_state has no row for the current workspace: run the migrations, or select a workspace.');
            }
            $this->current = $instance.'.'.$revision;
        }

        return $this->current;
    }

    /**
     * The state of the metadata as the current transaction sees it, its own uncommitted writes
     * included, read from the database at each call. Null when the workspace has no row yet (it is
     * being created).
     *
     * The revision alone would not do: rolled back to a savepoint, it goes back too, and the next
     * write takes the same number again. The row's xmin tells the two apart, since what is
     * written after a savepoint has a transaction id of its own.
     */
    public function uncommitted(): ?string
    {
        $state = $this->connection->fetchOne(
            \sprintf("SELECT instance || '.' || revision || '.' || xmin FROM core.metadata_state WHERE workspace_id = %s", WorkspaceScope::CURRENT),
        );

        return \is_string($state) ? $state : null;
    }

    public function reset(): void
    {
        $this->current = null;
    }
}
