<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Dashboard\Domain\Model\FilterType;
use App\Module\Dashboard\Domain\Model\PageFilter;
use App\Module\Record\Contract\Dto\RecordFilter;

/**
 * The filters of a page as they are chosen (DashboardFilters::read()).
 */
final readonly class FilterState
{
    /** @param list<ActiveFilter> $filters in the order of the page, those not offered included */
    public function __construct(
        public array $filters = [],
    ) {
    }

    /**
     * What the choices ask of the records of an object.
     *
     * @return list<RecordFilter>
     */
    public function on(string $object): array
    {
        $conditions = [];
        foreach ($this->filters as $active) {
            $path = $active->filter->pathOn($object);
            if (null === $path || !$active->isActive()) {
                continue;
            }
            if (FilterType::Period !== $active->filter->type) {
                $conditions[] = new RecordFilter($path->field, 'eq', $active->value, $path->via);
                continue;
            }
            if (null !== $active->from) {
                $conditions[] = new RecordFilter($path->field, 'gte', $active->from, $path->via);
            }
            if (null !== $active->until) {
                $conditions[] = new RecordFilter($path->field, 'lt', $active->until, $path->via);
            }
        }

        return $conditions;
    }

    /**
     * The filters holding records back, on an object or not on it.
     *
     * @return list<ActiveFilter>
     */
    public function active(string $object, bool $onIt = true): array
    {
        return array_values(array_filter($this->filters, static fn (ActiveFilter $active): bool => $active->isActive() && $onIt === (null !== $active->filter->pathOn($object))));
    }

    /**
     * The parameters that bring these choices back: those that are not the default ones.
     *
     * @return array<string, string>
     */
    public function query(): array
    {
        $query = [];
        foreach ($this->filters as $active) {
            if ($active->value === $active->filter->default) {
                continue;
            }
            // Empty: every record, where the default is some of them.
            $query[$active->filter->name] = $active->value ?? '';
            if (PageFilter::CUSTOM === $active->value) {
                $query += array_filter([
                    $active->filter->from() => $active->from?->format('Y-m-d'),
                    $active->filter->to() => $active->until?->modify('-1 day')->format('Y-m-d'),
                ]);
            }
        }

        return $query;
    }
}
