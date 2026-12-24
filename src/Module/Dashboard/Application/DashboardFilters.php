<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Dashboard\Domain\Model\DashboardDefinition;
use App\Module\Dashboard\Domain\Model\FieldPath;
use App\Module\Dashboard\Domain\Model\FilterType;
use App\Module\Dashboard\Domain\Model\PageFilter;
use App\Module\Dashboard\Domain\Model\PeriodPreset;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Preference\Contract\FormatsInterface;
use App\Module\Record\Contract\FieldAccessInterface;
use App\Module\Record\Contract\RecordLookupInterface;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The filters common to the tiles of a page, read from its address. A value that can't be one (an
 * option gone, a record the reader may not see) is none: the page and its tiles agree on it, as
 * both read it here.
 */
final readonly class DashboardFilters
{
    public function __construct(
        private DashboardFields $dashboardFields,
        private MetadataRegistryInterface $metadata,
        private AccessCheckerInterface $access,
        private FieldAccessInterface $fields,
        private RecordLookupInterface $lookup,
        private FormatsInterface $formats,
        private ClockInterface $clock,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param array<mixed> $query the parameters of the address; a filter that is not among them has
     *                            its default value, an empty one none
     */
    public function read(DashboardDefinition $dashboard, array $query): FilterState
    {
        $filters = [];
        foreach ($dashboard->filters as $filter) {
            $given = $query[$filter->name] ?? $filter->default;
            $given = \is_string($given) && '' !== $given ? $given : null;
            $offered = $this->isOffered($filter);
            $filters[] = match (true) {
                null === $given => new ActiveFilter($filter, null, offered: $offered),
                FilterType::Period === $filter->type => $this->period($filter, $given, $query, $offered),
                FilterType::Record === $filter->type => $this->record($filter, $given, $offered),
                FilterType::Choice === $filter->type => new ActiveFilter($filter, isset($this->choices($filter)[$given]) ? $given : null, text: $this->choices($filter)[$given] ?? '', offered: $offered),
            };
        }

        return new FilterState($filters);
    }

    /**
     * The options of a choice: those of every field it is on, each once.
     *
     * @return array<array-key, string> value => label
     */
    public function choices(PageFilter $filter): array
    {
        $choices = [];
        foreach ($filter->fields as $object => $path) {
            $field = $this->dashboardFields->find($object, FieldPath::parse($path));
            $choices += null === $field ? [] : $this->dashboardFields->choices($field);
        }

        return $choices;
    }

    /**
     * @param array<mixed> $query
     */
    private function period(PageFilter $filter, string $value, array $query, bool $offered): ActiveFilter
    {
        $formats = $this->formats->current();
        if (PageFilter::CUSTOM === $value) {
            $from = self::day($query[$filter->from()] ?? null, $formats->zone());
            $to = self::day($query[$filter->to()] ?? null, $formats->zone());
            $text = (null === $from ? '…' : $formats->date($from)).' – '.(null === $to ? '…' : $formats->date($to));

            return new ActiveFilter($filter, $value, $from, $to?->modify('+1 day'), $text, $offered);
        }
        $preset = PeriodPreset::tryFrom($value);
        if (null === $preset) {
            return new ActiveFilter($filter, null, offered: $offered);
        }
        [$from, $until] = $preset->range($formats->inZone($this->clock->now())->setTime(0, 0));

        return new ActiveFilter($filter, $value, $from, $until, $this->translator->trans('dashboard.period.'.$value), $offered);
    }

    private function record(PageFilter $filter, string $id, bool $offered): ActiveFilter
    {
        $object = $filter->object ?? '';
        if (!$this->metadata->hasObject($object) || !$this->access->canRecords($object, RecordAction::Read)) {
            return new ActiveFilter($filter, null, offered: false);
        }
        // Only a live record in their read scope has a label.
        $id = $this->metadata->getObject($object)->keyType->normalize($id);
        $label = null === $id ? null : $this->lookup->labels($object, [$id])[$id] ?? null;

        return new ActiveFilter($filter, null === $label ? null : $id, text: $label ?? '', offered: $offered);
    }

    /**
     * Whether the reader may read one of the fields the filter is on, and the records it chooses
     * among. One that is not offered holds all the same when the address or its default gives it a
     * value: its tiles are then not available, and never show more for it.
     */
    private function isOffered(PageFilter $filter): bool
    {
        if (null !== $filter->object && !$this->access->canRecords($filter->object, RecordAction::Read)) {
            return false;
        }

        return array_any($filter->fields, function (string $path, string $object): bool {
            $path = FieldPath::parse($path);
            $holder = $this->dashboardFields->holder($object, $path);
            $field = $holder->fields[$path->field] ?? null;

            return null !== $holder && null !== $field
                && $this->access->canRecords($object, RecordAction::Read)
                && $this->access->canRecords($holder->name, RecordAction::Read)
                && $this->fields->canRead($holder, $field)
                && (null === $path->via || $this->fields->canRead($this->metadata->getObject($object), $this->metadata->getObject($object)->field($path->via)));
        });
    }

    private static function day(mixed $value, \DateTimeZone $zone): ?\DateTimeImmutable
    {
        $day = \is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone) : false;

        return false !== $day && $day->format('Y-m-d') === $value ? $day : null;
    }
}
