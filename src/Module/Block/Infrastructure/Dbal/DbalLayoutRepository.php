<?php

declare(strict_types=1);

namespace App\Module\Block\Infrastructure\Dbal;

use App\Module\Block\Domain\Model\Area;
use App\Module\Block\Domain\Model\Region;
use App\Module\Block\Domain\Repository\LayoutRepository;
use App\Shared\Database\WorkspaceScope;
use App\Shared\Transaction\TransactionRunner;
use App\Shared\Workspace\WorkspaceSwitched;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\Service\ResetInterface;

/**
 * core.block_layout: the current workspace's rows (its id set by the trigger on insert). Every page
 * asks for each of its regions: they are read once, all together, for a request.
 */
#[AsAlias(LayoutRepository::class)]
final class DbalLayoutRepository implements LayoutRepository, ResetInterface
{
    /** @var array<string, list<string>>|null by "<region>/<area>" */
    private ?array $layouts = null;

    /** Written in a transaction still open: what is read now may be rolled back, so it isn't kept. */
    private bool $unsettled = false;

    public function __construct(
        private readonly Connection $connection,
        private readonly TransactionRunner $transactions,
    ) {
    }

    public function find(Region $region, Area $area): ?array
    {
        return $this->all()[self::key($region, $area)] ?? null;
    }

    public function save(Region $region, Area $area, array $blocks): void
    {
        $this->connection->executeStatement(
            \sprintf('INSERT INTO core.block_layout (workspace_id, region, area, blocks) VALUES (%s, ?, ?, ?) ON CONFLICT (workspace_id, region, area) DO UPDATE SET blocks = EXCLUDED.blocks', WorkspaceScope::CURRENT),
            [$region->value, $area->value, json_encode($blocks, \JSON_THROW_ON_ERROR)],
        );
        $this->written();
    }

    public function delete(Region $region, Area $area): void
    {
        $this->connection->executeStatement(
            \sprintf('DELETE FROM core.block_layout WHERE workspace_id = %s AND region = ? AND area = ?', WorkspaceScope::CURRENT),
            [$region->value, $area->value],
        );
        $this->written();
    }

    public function deleteAll(): void
    {
        $this->connection->executeStatement(\sprintf('DELETE FROM core.block_layout WHERE workspace_id = %s', WorkspaceScope::CURRENT));
        $this->written();
    }

    #[AsEventListener(event: WorkspaceSwitched::class)]
    public function forget(): void
    {
        $this->layouts = null;
    }

    public function reset(): void
    {
        $this->layouts = null;
        $this->unsettled = false;
    }

    /**
     * @return array<string, list<string>>
     */
    private function all(): array
    {
        if (null !== $this->layouts) {
            return $this->layouts;
        }
        $layouts = [];
        foreach ($this->connection->fetchAllAssociative(\sprintf('SELECT region, area, blocks FROM core.block_layout WHERE workspace_id = %s', WorkspaceScope::CURRENT)) as $row) {
            $blocks = \is_string($row['blocks']) ? json_decode($row['blocks'], true) : null;
            // One written by hand that isn't a list: as if there were none.
            if (\is_array($blocks) && \is_string($row['region']) && \is_string($row['area'])) {
                $layouts[$row['region'].'/'.$row['area']] = array_values(array_filter($blocks, \is_string(...)));
            }
        }

        if (!$this->unsettled) {
            $this->layouts = $layouts;
        }

        return $layouts;
    }

    private static function key(Region $region, Area $area): string
    {
        return $region->value.'/'.$area->value;
    }

    private function written(): void
    {
        $this->forget();
        $this->unsettled = true;
        // At once when no transaction is open.
        $this->transactions->whenDone($this->reset(...));
    }
}
