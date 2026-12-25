<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Dashboard\Domain\Model\DashboardDefinition;
use App\Module\Dashboard\Domain\Model\FieldPath;
use App\Module\Dashboard\Domain\Model\PageFilter;
use App\Module\Dashboard\Domain\Model\TileDefinition;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A dashboard one may open, as the start of one's own: a YAML for the editor, saved by nobody. Only
 * what the reader may read goes in it, or its source would tell what the page does not: a tile on
 * anything else is left out, and so, without a word as on the page, are the columns and the
 * filters. Nor do its roles and its comments, which its readers never see. The texts are in the
 * reader's language: a dashboard of one's own has no translations.
 */
final readonly class DashboardCopy
{
    private const int MAX_LABEL_LENGTH = 100;

    public function __construct(
        private Dashboards $dashboards,
        #[Autowire(service: 'app.dashboard.personal.fields')]
        private DashboardFields $fields,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @return array{source: string, left_out: int}|null the source, and how many tiles are not in it;
     *                                                   null when there is no such dashboard for the reader
     */
    public function of(string $name): ?array
    {
        $dashboard = $this->dashboards->find($name);
        $definition = $this->dashboards->open($name);
        if (null === $dashboard || null === $definition) {
            return null;
        }
        $label = mb_substr($this->translator->trans('dashboard.copy.label', ['%label%' => $definition->label]), 0, self::MAX_LABEL_LENGTH);
        $data = [] === $definition->tiles ? [] : DashboardYaml::parse($dashboard->source);
        $data = \is_array($data) ? $data : [];
        unset($data['roles'], $data['description']);
        $tiles = $this->tiles($data['tiles'] ?? null, $definition);
        $filters = $this->filters($data['filters'] ?? null, $definition);
        unset($data['label'], $data['filters'], $data['tiles']);

        return [
            'source' => DashboardYaml::dump([
                'label' => $label,
                ...(null === $definition->description ? [] : ['description' => $definition->description]),
                ...$data,
                ...([] === $filters ? [] : ['filters' => $filters]),
                'tiles' => $tiles,
            ]),
            'left_out' => \count($definition->tiles) - \count($tiles),
        ];
    }

    /**
     * @return list<array<mixed>>
     */
    private function tiles(mixed $data, DashboardDefinition $definition): array
    {
        $tiles = [];
        foreach ($definition->tiles as $i => $tile) {
            $written = \is_array($data) ? $data[$i] ?? null : null;
            if (!\is_array($written)) {
                continue;
            }
            $columns = array_values(array_filter($tile->fields, fn (string $field): bool => $this->isReadable($tile->object, new FieldPath($field))));
            if ($this->isShown($tile, $columns)) {
                $tiles[] = array_replace($written, ['label' => $tile->label], [] === $tile->fields ? [] : ['fields' => $columns]);
            }
        }

        return $tiles;
    }

    /**
     * @param list<string> $columns those of its fields that may be read
     */
    private function isShown(TileDefinition $tile, array $columns): bool
    {
        if (!$this->isReadable($tile->object, new FieldPath('id')) || ([] !== $tile->fields && [] === $columns)) {
            return false;
        }
        $hidden = array_diff($tile->fields, $columns);

        return array_all($tile->paths(), fn (FieldPath $path): bool => $this->isReadable($tile->object, $path)
            || (null === $path->via && \in_array($path->field, $hidden, true) && !$this->usesBesideColumns($tile, $path->field)));
    }

    /** Whether a list names the field to choose or sort its records too, not to show it alone. */
    private function usesBesideColumns(TileDefinition $tile, string $field): bool
    {
        return $field === $tile->sort || array_any($tile->filters, static fn ($filter): bool => $field === $filter->field);
    }

    /**
     * @return list<array<mixed>>
     */
    private function filters(mixed $data, DashboardDefinition $definition): array
    {
        $filters = [];
        foreach ($definition->filters as $i => $filter) {
            $written = \is_array($data) ? $data[$i] ?? null : null;
            $fields = array_filter($filter->fields, fn (string $path, string $object): bool => $this->isReadable($object, FieldPath::parse($path)), \ARRAY_FILTER_USE_BOTH);
            if (!\is_array($written) || [] === $fields) {
                continue;
            }
            $written = array_replace($written, ['label' => $filter->label, 'fields' => $fields]);
            if ($fields !== $filter->fields && !$this->hasDefault($filter, $fields)) {
                unset($written['default']);
            }
            $filters[] = $written;
        }

        return $filters;
    }

    /**
     * Whether a filter's default is still one of its choices with the fields left.
     *
     * @param array<string, string> $fields
     */
    private function hasDefault(PageFilter $filter, array $fields): bool
    {
        return null === $filter->default || null !== $filter->object || array_any($fields, function (string $path, string $object) use ($filter): bool {
            $field = $this->fields->find($object, FieldPath::parse($path));

            return null !== $field && ($this->fields->isDate($field) || isset($this->fields->choices($field)[$filter->default]));
        });
    }

    private function isReadable(string $object, FieldPath $path): bool
    {
        return null === $path->via && 'id' === $path->field
            ? null !== $this->fields->holder($object, $path)
            : null !== $this->fields->find($object, $path);
    }
}
