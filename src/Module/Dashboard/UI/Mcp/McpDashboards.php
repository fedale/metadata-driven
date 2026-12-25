<?php

declare(strict_types=1);

namespace App\Module\Dashboard\UI\Mcp;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Dashboard\Application\ActiveFilter;
use App\Module\Dashboard\Application\DashboardFilters;
use App\Module\Dashboard\Application\DashboardTiles;
use App\Module\Dashboard\Application\FilterState;
use App\Module\Dashboard\Application\TileContent;
use App\Module\Dashboard\Application\TileUnavailable;
use App\Module\Dashboard\Domain\Exception\InvalidDashboard;
use App\Module\Dashboard\Domain\Model\DashboardDefinition;
use App\Module\Dashboard\Domain\Model\FilterType;
use App\Module\Dashboard\Domain\Model\PageFilter;
use App\Module\Dashboard\Domain\Model\TileDefinition;
use App\Module\Dashboard\Domain\Model\TileType;
use App\Shared\Mcp\McpCallers;
use App\Shared\Mcp\McpToolFailed;
use App\Shared\Message\Message;
use App\Shared\Message\MessageTranslator;

/**
 * What the dashboard tools of the MCP server share: who may use them (reading one: whoever may
 * open its page; its definition: whoever administers the model, and to change it, a caller
 * allowed to), a dashboard's tiles as JSON, read with the caller's own rights as its page is.
 */
final readonly class McpDashboards
{
    /** The rows of each tile when all of them are given at once. */
    public const int ROWS = 20;

    public function __construct(
        private AccessCheckerInterface $access,
        private McpCallers $callers,
        private DashboardTiles $tiles,
        private DashboardFilters $filters,
        private MessageTranslator $messages,
    ) {
    }

    /**
     * @throws McpToolFailed
     */
    public function reader(): void
    {
        if (null === $this->callers->current()) {
            throw new McpToolFailed('An API key, a personal token, an application or the assistant of the application reads the dashboards.');
        }
    }

    /**
     * @param bool $changes whether the call changes a dashboard
     *
     * @throws McpToolFailed
     */
    public function administrator(bool $changes): void
    {
        $this->reader();
        if (!$this->access->canAdminister()) {
            throw new McpToolFailed('The definition of a dashboard is for whoever administers the model (admin.metadata), which you do not: read_dashboard shows what it holds.');
        }
        if ($changes && true !== $this->callers->current()?->changesModel) {
            throw new McpToolFailed('This connection may not change the model: its token reads only, or its application was not allowed model:write. Connect again allowing it.');
        }
    }

    /**
     * The filters of the page as the caller chooses them; one not given has its default. What the
     * page would pass over (a filter that is not there, a value that is none) is refused: the
     * numbers would be other than those asked for.
     *
     * @param array<mixed> $given filter => value; empty for none
     *
     * @throws McpToolFailed
     */
    public function choose(DashboardDefinition $dashboard, array $given): FilterState
    {
        $offered = [];
        foreach ($this->filters->read($dashboard, [])->filters as $active) {
            if ($active->offered) {
                $offered[$active->filter->name] = $active->filter;
            }
        }
        $query = [];
        foreach ($given as $name => $value) {
            $filter = $offered[$name] ?? throw new McpToolFailed(\sprintf('No filter "%s" on this dashboard for you: %s.', $name, [] === $offered ? 'it has none' : 'it has '.implode(', ', array_keys($offered))));
            $value = \is_bool($value) ? ($value ? 'true' : 'false') : (\is_scalar($value) ? (string) $value : throw new McpToolFailed(\sprintf('The filter "%s" takes one value: %s.', $name, $this->values($filter))));
            if (FilterType::Period === $filter->type && 1 === preg_match('/^(\d{4}-\d\d-\d\d)?\.\.(\d{4}-\d\d-\d\d)?$/D', $value, $days, \PREG_UNMATCHED_AS_NULL)) {
                $query += [$filter->name => PageFilter::CUSTOM, $filter->from() => $days[1] ?? null, $filter->to() => $days[2] ?? null];
                continue;
            }
            // Without its days the page would take it for no period at all.
            $query[$filter->name] = PageFilter::CUSTOM === $value ? '..' : $value;
        }
        $state = $this->filters->read($dashboard, $query);
        foreach ($state->filters as $active) {
            $asked = $query[$active->filter->name] ?? null;
            if (null === $asked || '' === $asked) {
                continue;
            }
            $lost = null === $active->value
                || PageFilter::CUSTOM === $active->value && ((null === $active->from) !== (null === $query[$active->filter->from()]) || (null === $active->until) !== (null === $query[$active->filter->to()]) || !$active->isActive());
            if ($lost) {
                throw new McpToolFailed(\sprintf('"%s" is no value of the filter "%s": %s.', \is_scalar($given[$active->filter->name]) ? (string) $given[$active->filter->name] : '', $active->filter->name, $this->values($active->filter)));
            }
        }

        return $state;
    }

    /**
     * The dashboard with the caller's numbers.
     *
     * @param int|null $only the one tile to give, from 1, with all of its rows
     *
     * @return array<string, mixed>
     */
    public function shown(DashboardDefinition $dashboard, FilterState $state, ?int $only = null): array
    {
        $tiles = [];
        foreach ($dashboard->tiles as $i => $tile) {
            if (null === $only || $only === $i + 1) {
                $tiles[] = $this->tile($i + 1, $tile, $state, null === $only ? self::ROWS : null);
            }
        }

        return [
            'title' => $dashboard->label,
            'description' => $dashboard->description,
            'filters' => array_map($this->filter(...), array_values(array_filter($state->filters, static fn (ActiveFilter $active): bool => $active->offered))),
            'tiles' => $tiles,
        ];
    }

    /**
     * Runs a change of a dashboard; what is wrong with it comes back in words, all at once.
     *
     * @template T
     *
     * @param callable(): T $change
     *
     * @return T
     *
     * @throws McpToolFailed
     */
    public function checked(callable $change): mixed
    {
        try {
            return $change();
        } catch (InvalidDashboard $e) {
            throw new McpToolFailed(implode("\n", array_map($this->text(...), $e->problems)), 0, $e);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function filter(ActiveFilter $active): array
    {
        $filter = $active->filter;

        return [
            'name' => $filter->name,
            'type' => $filter->type->value,
            'label' => $filter->label,
            'value' => PageFilter::CUSTOM === $active->value ? $active->from?->format('Y-m-d').'..'.$active->until?->modify('-1 day')->format('Y-m-d') : $active->value,
            'shown' => null === $active->value ? null : $active->text,
        ] + match ($filter->type) {
            FilterType::Record => ['object' => $filter->object],
            FilterType::Choice => ['choices' => (object) $this->filters->choices($filter)],
            FilterType::Period => [],
        };
    }

    private function values(PageFilter $filter): string
    {
        return match ($filter->type) {
            FilterType::Period => 'write this_month, last_year... or two days, 2026-01-01..2026-03-31, one of which may be left out',
            FilterType::Record => \sprintf('write the id of a record of "%s" you may read, as search_records gives it', $filter->object),
            FilterType::Choice => 'write one of '.implode(', ', array_keys($this->filters->choices($filter))),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function tile(int $number, TileDefinition $tile, FilterState $state, ?int $rows): array
    {
        $about = ['tile' => $number, 'type' => $tile->type->value, 'title' => $tile->label, 'object' => $tile->object];
        try {
            $content = $this->tiles->show($tile, $state->on($tile->object));
        } catch (TileUnavailable $e) {
            // Why, for who can do something about it, as on the page: it names objects and fields.
            return $about + ['available' => false] + ($this->access->canAdminister() ? ['reason' => $this->text($e->reason)] : []);
        }
        $about += ['available' => true, 'records' => $content->records];
        $passed = array_map(static fn (ActiveFilter $active): string => $active->filter->name, $state->active($tile->object, onIt: false));
        if ([] !== $passed) {
            $about['notFilteredBy'] = $passed;
        }

        return $about + (TileType::Number === $tile->type ? ['value' => $content->value] : self::table($content, $rows));
    }

    /**
     * The rows as the tile's table has them; a chart's hold the values it draws.
     *
     * @return array<string, mixed>
     */
    private static function table(TileContent $content, ?int $most): array
    {
        $rows = [];
        foreach (\array_slice($content->rows, 0, $most) as $row) {
            $rows[] = null === $row['record'] ? $row['cells'] : ['id' => $row['record'], 'cells' => $row['cells']];
        }

        return ['columns' => array_column($content->columns, 'label'), 'rows' => $rows]
            + ([] === $content->totals ? [] : ['total' => $content->totals])
            + ['more' => $content->more || \count($rows) < \count($content->rows)];
    }

    private function text(string|Message $message): string
    {
        return $message instanceof Message ? $this->messages->trans($message) : $message;
    }
}
