<?php

declare(strict_types=1);

namespace App\Module\Record\Application;

use App\Module\FieldType\Contract\Dto\Widget;
use App\Module\FieldType\Contract\Dto\WidgetKind;
use App\Module\FieldType\Contract\FieldTypeRegistryInterface;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Preference\Contract\Dto\Formats;
use App\Module\Preference\Contract\FormatsInterface;
use App\Module\Record\Contract\Dto\RecordGroup;
use App\Module\Record\Contract\Dto\RecordGrouping;
use App\Module\Record\Contract\Dto\RecordMeasure;
use App\Module\Record\Contract\Dto\RecordOutput;
use App\Module\Record\Contract\RecordTextsInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

final readonly class RecordTexts implements RecordTextsInterface
{
    /** An average has decimals even when its numbers have none. */
    private const int AVERAGE_DECIMALS = 2;

    public function __construct(
        private FieldTypeRegistryInterface $fieldTypes,
        private FormatsInterface $formats,
        private RecordNames $names,
        // The options of a related object's field in the reader's language.
        #[Target('localizedMetadata')]
        private MetadataRegistryInterface $metadata,
    ) {
    }

    public function ofRecords(ObjectDefinitionDto $object, array $records, array $fields): array
    {
        $formats = $this->formats->current();
        $texts = array_fill(0, \count($records), []);
        foreach ($fields as $name) {
            $values = array_map(static fn (RecordOutput $record): mixed => $record->values[$name] ?? null, $records);
            foreach ($this->ofValues($object->field($name), $values, $formats) as $i => $text) {
                $texts[$i][$name] = $text;
            }
        }

        return $texts;
    }

    public function ofGroups(ObjectDefinitionDto $object, RecordGrouping $grouping, array $groups): array
    {
        $formats = $this->formats->current();
        $values = array_map(static fn (RecordGroup $group): string|int|bool|null => $group->value, $groups);
        if (null === $grouping->period) {
            $holder = null === $grouping->via ? $object : $this->metadata->getObject((string) $object->field($grouping->via)->relation()?->target);

            return $this->ofValues($holder->field($grouping->field), $values, $formats);
        }

        return array_map(static fn (string|int|bool|null $value): string => \is_string($value) ? self::period($grouping->period, $value, $formats) : (string) $value, $values);
    }

    public function ofMeasure(ObjectDefinitionDto $object, RecordMeasure $measure, string|int|null $value): string
    {
        if (null === $value) {
            return '';
        }
        $widget = $this->widget($object->field($measure->field));
        $formats = $this->formats->current();
        if (\in_array($widget->kind, [WidgetKind::Date, WidgetKind::DateTime], true)) {
            return RecordValueText::when($widget, $value, $formats);
        }
        $decimals = RecordValueText::decimals($widget);

        return is_numeric($value) ? $formats->number($value, 'avg' === $measure->function ? max(self::AVERAGE_DECIMALS, $decimals) : $decimals) : $value;
    }

    /**
     * The names of the records pointed at are read once for all the values.
     *
     * @param list<mixed> $values
     *
     * @return list<string>
     */
    private function ofValues(FieldDefinitionDto $field, array $values, Formats $formats): array
    {
        $widget = $this->widget($field);
        $target = $field->target();
        $names = null === $target ? [] : $this->names->of($target, array_values(array_unique(array_merge(...array_map(self::ids(...), $values)))));

        return array_map(static function (mixed $value) use ($widget, $formats, $target, $names): string {
            $linked = null === $target || null === $value ? null : implode(', ', array_map(static fn (string $id): string => $names[$id] ?? RecordLabels::fallback($id), self::ids($value)));

            return RecordValueText::of($widget, $value, $formats, $linked);
        }, $values);
    }

    private function widget(FieldDefinitionDto $field): Widget
    {
        return $this->fieldTypes->get($field->type)->widget($field->settings);
    }

    /**
     * A period as RecordGrouping::PERIODS writes it, for a reader: a day in their format, a month
     * in words; a week (2026-W12) and a year as they are.
     */
    private static function period(string $period, string $value, Formats $formats): string
    {
        if ('quarter' === $period) {
            return implode(' ', array_reverse(explode('-', $value)));
        }
        if (!\in_array($period, ['day', 'month'], true)) {
            return $value;
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', 'month' === $period ? $value.'-01' : $value, new \DateTimeZone('UTC'));
        if (false === $day) {
            return $value;
        }
        if ('day' === $period) {
            return $formats->date($day);
        }
        $pattern = (new \IntlDatePatternGenerator($formats->locale))->getBestPattern('yMMMM');
        $text = (new \IntlDateFormatter($formats->locale, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, 'UTC', null, false === $pattern ? 'MMMM y' : $pattern))->format($day);

        return false === $text ? $value : $text;
    }

    /**
     * @return list<string>
     */
    private static function ids(mixed $value): array
    {
        return array_values(array_map(strval(...), array_filter(\is_array($value) ? $value : [$value], static fn (mixed $id): bool => \is_string($id) || \is_int($id))));
    }
}
