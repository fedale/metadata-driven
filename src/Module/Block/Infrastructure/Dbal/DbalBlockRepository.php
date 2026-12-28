<?php

declare(strict_types=1);

namespace App\Module\Block\Infrastructure\Dbal;

use App\Module\Block\Domain\Model\Block;
use App\Module\Block\Domain\Repository\BlockRepository;
use App\Shared\Database\WorkspaceScope;
use App\Shared\Transaction\TransactionRunner;
use App\Shared\Workspace\WorkspaceSwitched;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\Service\ResetInterface;

/**
 * core.block: the current workspace's rows (its id set by the trigger on insert), read once for a
 * request: each region of a page may hold some.
 */
#[AsAlias(BlockRepository::class)]
final class DbalBlockRepository implements BlockRepository, ResetInterface
{
    /** @var array<string, Block>|null */
    private ?array $blocks = null;

    /** Written in a transaction still open: what is read now may be rolled back, so it isn't kept. */
    private bool $unsettled = false;

    public function __construct(
        private readonly Connection $connection,
        private readonly TransactionRunner $transactions,
    ) {
    }

    public function all(): array
    {
        if (null !== $this->blocks) {
            return $this->blocks;
        }
        $blocks = [];
        foreach ($this->connection->fetchAllAssociative(\sprintf('SELECT id, name, source FROM core.block WHERE workspace_id = %s ORDER BY name', WorkspaceScope::CURRENT)) as $row) {
            if (\is_string($row['id']) && \is_string($row['name']) && \is_string($row['source'])) {
                $blocks[$row['id']] = new Block($row['id'], $row['name'], $row['source']);
            }
        }

        if (!$this->unsettled) {
            $this->blocks = $blocks;
        }

        return $blocks;
    }

    public function save(Block $block): void
    {
        $updated = $this->connection->executeStatement(
            \sprintf('UPDATE core.block SET name = ?, source = ? WHERE workspace_id = %s AND id = ?', WorkspaceScope::CURRENT),
            [$block->name, $block->source, $block->id],
        );
        if (0 === $updated) {
            $this->connection->insert('core.block', ['id' => $block->id, 'name' => $block->name, 'source' => $block->source]);
        }
        $this->written();
    }

    public function delete(string $id): void
    {
        $this->connection->executeStatement(\sprintf('DELETE FROM core.block WHERE workspace_id = %s AND id = ?', WorkspaceScope::CURRENT), [$id]);
        $this->written();
    }

    #[AsEventListener(event: WorkspaceSwitched::class)]
    public function forget(): void
    {
        $this->blocks = null;
    }

    public function reset(): void
    {
        $this->blocks = null;
        $this->unsettled = false;
    }

    private function written(): void
    {
        $this->forget();
        $this->unsettled = true;
        // At once when no transaction is open.
        $this->transactions->whenDone($this->reset(...));
    }
}
