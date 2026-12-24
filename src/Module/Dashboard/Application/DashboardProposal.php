<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Dashboard\Domain\Model\FilterType;
use App\Module\Dashboard\Domain\Model\PageFilter;
use App\Module\Dashboard\Domain\Model\TileType;
use App\Module\Metadata\Contract\Dto\FieldDefinitionDto;
use App\Module\Metadata\Contract\Dto\FormNodeDto;
use App\Module\Metadata\Contract\Dto\FormNodeMode;
use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Yaml\Yaml;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A first dashboard for an object, or for a form and the objects it joins, from what their fields
 * are: how many records and their amounts, along time, by status, by related record, the latest
 * ones, and the filters common to them. Only a proposal: a YAML for the editor, saved by nobody.
 *
 * It looks at the types of the fields and their order, never at their names or at the records. The
 * fields only some may read are left out: their tiles would be missing for the others.
 */
final readonly class DashboardProposal
{
    /** The numbers of the first row. */
    private const int MAX_NUMBERS = 4;
    /** The objects of a form, its own included. */
    private const int MAX_OBJECTS = 5;
    private const int MAX_COLUMNS = 5;
    private const int MAX_LABEL_LENGTH = 100;

    public function __construct(
        #[Target('localizedMetadata')]
        private MetadataRegistryInterface $metadata,
        private DashboardFields $fields,
        private TranslatorInterface $translator,
    ) {
    }

    public function ofObject(string $name): string
    {
        $object = $this->metadata->getObject($name);

        return $this->proposed($object->labelPlural, $object, $this->usable($object, null), []);
    }

    /**
     * The form's own object as ofObject(), with the fields the form shows and those computed; then the objects
     * of its sections, those of the first level filtered through the relation with it.
     */
    public function ofForm(string $name): string
    {
        $form = $this->metadata->getForm($name);
        $root = $this->metadata->getObject($form->root->object);
        $sections = [];
        $this->collect($form->root, $sections);
        unset($sections[$root->name]);

        return $this->proposed($form->label, $root, $this->usable($root, $form->root), \array_slice($sections, 0, self::MAX_OBJECTS - 1));
    }

    /**
     * @param array<string, FormNodeDto> $sections object => the first section on it
     */
    private function collect(FormNodeDto $node, array &$sections): void
    {
        foreach ($node->sections as $section) {
            if ($this->metadata->hasObject($section->object)) {
                $sections[$section->object] ??= $section;
            }
        }
        foreach ($node->sections as $section) {
            $this->collect($section, $sections);
        }
    }

    /**
     * @param array<string, FieldDefinitionDto> $fields   those of the object to look at
     * @param array<string, FormNodeDto>        $sections
     */
    private function proposed(string $label, ObjectDefinitionDto $object, array $fields, array $sections): string
    {
        $numbers = [$this->number($object->labelPlural, $object, 'count')];
        foreach (\array_slice($this->measures($fields), 0, 2) as $value) {
            $numbers[] = $this->number($this->valueLabel($value, $fields), $object, $value);
        }
        $charts = $this->charts($object, $fields);
        foreach ($sections as $section) {
            $related = $this->metadata->getObject($section->object);
            if (FormNodeMode::Many === $section->mode) {
                $numbers[] = $this->number($related->labelPlural, $related, 'count');
            }
            // The relation with the form's own object says nothing new: its records are the same.
            $charts = [...$charts, ...\array_slice($this->charts($related, array_diff_key($this->usable($related, $section), [(string) $section->via => true])), 0, 2)];
        }

        $numbers = \array_slice($numbers, 0, self::MAX_NUMBERS);
        foreach (array_keys($numbers) as $i) {
            $numbers[$i]['width'] = intdiv(12, \count($numbers));
        }
        // Two in a row; the last one alone takes it all.
        if (1 === \count($charts) % 2) {
            $charts[array_key_last($charts)]['width'] = 12;
        }
        $latest = $this->latest($object, $fields);
        $filters = $this->filters($object, $fields, $sections);

        return Yaml::dump([
            'label' => self::short($label),
            ...([] === $filters ? [] : ['filters' => $filters]),
            'tiles' => [...$numbers, ...$charts, ...(null === $latest ? [] : [$latest])],
        ], 3, 2);
    }

    /**
     * The fields to look at, the system's left out: the object's own, or those a form shows, then
     * the computed ones, which no form has.
     *
     * @return array<string, FieldDefinitionDto>
     */
    private function usable(ObjectDefinitionDto $object, ?FormNodeDto $node): array
    {
        $own = array_filter($object->ownFields(), static fn (FieldDefinitionDto $field): bool => [] === $field->readGuards);
        if (null === $node) {
            return $own;
        }

        $shown = [];
        foreach ($node->fieldNames($object) as $name) {
            if (isset($own[$name])) {
                $shown[$name] = $own[$name];
            }
        }

        return [...$shown, ...array_filter($own, static fn (FieldDefinitionDto $field): bool => $field->isComputed())];
    }

    /**
     * Along time, by status or option, by related record: at most one of each, two by option.
     *
     * @param array<string, FieldDefinitionDto> $fields
     *
     * @return list<array<string, mixed>>
     */
    private function charts(ObjectDefinitionDto $object, array $fields): array
    {
        // An amount says more than how many, where there is one that adds up.
        $value = $this->measures($fields)[0] ?? 'count';
        $value = str_starts_with($value, 'sum.') ? $value : 'count';
        $charts = [];
        $date = $this->first($fields, $this->fields->isDate(...));
        if (null !== $date) {
            $charts[] = $this->chart(TileType::Line, $object, $fields, $date, $value);
        }
        $options = array_filter($this->groupable($fields), fn (FieldDefinitionDto $field): bool => [] !== $this->fields->choices($field));
        // A yes/no tells less than a status: after them all.
        uasort($options, fn (FieldDefinitionDto $a, FieldDefinitionDto $b): int => $this->isYesNo($a) <=> $this->isYesNo($b));
        foreach (\array_slice(array_keys($options), 0, 2) as $name) {
            $type = \count($this->fields->choices($options[$name])) < TileType::Pie->maxLimit() ? TileType::Pie : TileType::Bar;
            $charts[] = $this->chart($type, $object, $fields, $name, 'count');
        }
        $relation = $this->first($fields, static fn (FieldDefinitionDto $field): bool => null !== $field->relation());
        if (null !== $relation) {
            $charts[] = $this->chart(TileType::Bar, $object, $fields, $relation, $value);
        }

        return $charts;
    }

    /**
     * @param array<string, FieldDefinitionDto> $fields
     *
     * @return array<string, mixed>
     */
    private function chart(TileType $type, ObjectDefinitionDto $object, array $fields, string $by, string $value): array
    {
        $label = $this->translator->trans('admin.dashboard.proposal.by', [
            '%value%' => 'count' === $value ? $object->labelPlural : $this->valueLabel($value, $fields),
            '%field%' => $fields[$by]->label,
        ]);

        return ['type' => $type->value, 'label' => self::short($label), 'object' => $object->name, 'group_by' => $by, 'value' => $value];
    }

    /**
     * @return array<string, mixed>
     */
    private function number(string $label, ObjectDefinitionDto $object, string $value): array
    {
        return ['type' => TileType::Number->value, 'label' => self::short($label), 'object' => $object->name, 'value' => $value];
    }

    /**
     * The newest records, named first.
     *
     * @param array<string, FieldDefinitionDto> $fields
     *
     * @return array<string, mixed>|null null when there is no field to show
     */
    private function latest(ObjectDefinitionDto $object, array $fields): ?array
    {
        $shown = array_keys(array_filter($fields, static fn (FieldDefinitionDto $field): bool => !\in_array($field->type, DashboardTiles::NOT_SHOWN, true)));
        if ([] === $shown) {
            return null;
        }
        if (null !== $object->labelField && \in_array($object->labelField, $shown, true)) {
            $shown = array_values(array_unique([$object->labelField, ...$shown]));
        }

        return [
            'type' => TileType::Records->value,
            'label' => self::short($this->translator->trans('admin.dashboard.proposal.latest', ['%objects%' => $object->labelPlural])),
            'object' => $object->name,
            'fields' => \array_slice($shown, 0, self::MAX_COLUMNS),
            'width' => 12,
        ];
    }

    /**
     * What the numbers add up to. One with decimals is taken for an amount, summed; a whole one may be
     * an age or a score as well as a quantity: its average is right for them all.
     *
     * @param array<string, FieldDefinitionDto> $fields
     *
     * @return list<string> the sums first
     */
    private function measures(array $fields): array
    {
        $sums = $averages = [];
        foreach ($this->groupable($fields) as $name => $field) {
            if ($this->fields->hasDecimals($field)) {
                $sums[] = 'sum.'.$name;
            } elseif ($this->fields->isNumber($field)) {
                $averages[] = 'avg.'.$name;
            }
        }

        return [...$sums, ...$averages];
    }

    /**
     * A period, a related record and an option of the object, one of each at most; on the objects of
     * the form's first sections too, through their relation with it.
     *
     * @param array<string, FieldDefinitionDto> $fields
     * @param array<string, FormNodeDto>        $sections
     *
     * @return list<array<string, mixed>>
     */
    private function filters(ObjectDefinitionDto $object, array $fields, array $sections): array
    {
        $chosen = [
            FilterType::Period->value => $this->first($fields, $this->fields->isDate(...)),
            FilterType::Record->value => $this->first($fields, static fn (FieldDefinitionDto $field): bool => null !== $field->relation()),
            FilterType::Choice->value => $this->first($fields, fn (FieldDefinitionDto $field): bool => [] !== $this->fields->choices($field) && !$this->isYesNo($field)),
        ];
        $filters = [];
        foreach (array_filter($chosen) as $type => $name) {
            $on = [$object->name => $name];
            foreach ($sections as $section) {
                if (null !== $section->via && $object->name === $this->fields->target($section->object, $section->via)) {
                    $on[$section->object] = $section->via.'.'.$name;
                }
            }
            $target = FilterType::Record->value === $type ? $fields[$name]->relation()?->target : null;
            $filters[] = [
                'name' => \in_array($name, PageFilter::RESERVED_NAMES, true) || 1 === preg_match('/_(from|to)$/D', $name) || \strlen($name) > 50 ? $type : $name,
                'type' => $type,
                'label' => self::short($fields[$name]->label),
                ...(null === $target ? [] : ['object' => $target]),
                'fields' => $on,
            ];
        }

        return $filters;
    }

    /**
     * @param array<string, FieldDefinitionDto>  $fields
     * @param \Closure(FieldDefinitionDto): bool $test
     */
    private function first(array $fields, \Closure $test): ?string
    {
        return array_find_key($this->groupable($fields), $test);
    }

    /**
     * @param array<string, FieldDefinitionDto> $fields
     *
     * @return array<string, FieldDefinitionDto>
     */
    private function groupable(array $fields): array
    {
        return array_filter($fields, $this->fields->isGroupable(...));
    }

    private function isYesNo(FieldDefinitionDto $field): bool
    {
        return ['true', 'false'] === array_keys($this->fields->choices($field));
    }

    /**
     * @param array<string, FieldDefinitionDto> $fields
     */
    private function valueLabel(string $value, array $fields): string
    {
        [$function, $field] = explode('.', $value, 2);

        return $this->translator->trans('dashboard.value.'.$function, ['%field%' => $fields[$field]->label]);
    }

    private static function short(string $label): string
    {
        return mb_strlen($label) > self::MAX_LABEL_LENGTH ? mb_substr($label, 0, self::MAX_LABEL_LENGTH - 1).'…' : $label;
    }
}
