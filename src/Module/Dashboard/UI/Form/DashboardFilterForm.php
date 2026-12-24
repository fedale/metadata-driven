<?php

declare(strict_types=1);

namespace App\Module\Dashboard\UI\Form;

use App\Module\Dashboard\Application\ActiveFilter;
use App\Module\Dashboard\Application\DashboardFilters;
use App\Module\Dashboard\Application\FilterState;
use App\Module\Dashboard\Domain\Model\FilterType;
use App\Module\Dashboard\Domain\Model\PageFilter;
use App\Module\Dashboard\Domain\Model\PeriodPreset;
use Fedale\GridviewBundle\Form\Control\ControlBuilder;
use Fedale\GridviewBundle\Form\Control\ControlType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The controls of a page's filters, showing what is chosen. The form only writes the address: what
 * is chosen is read from it (DashboardFilters), whoever wrote it.
 */
final readonly class DashboardFilterForm
{
    public function __construct(
        private FormFactoryInterface $forms,
        private ControlBuilder $controls,
        private DashboardFilters $filters,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @return FormInterface<mixed>|null null when the reader has no filter to choose
     */
    public function create(string $dashboard, FilterState $state): ?FormInterface
    {
        // Without a name: the parameters are the filters' own.
        $builder = $this->forms->createNamedBuilder('', FormType::class, null, [
            'method' => 'GET',
            'action' => $this->urls->generate('dashboard_show', ['name' => $dashboard]),
            'csrf_protection' => false,
        ]);
        foreach ($state->filters as $active) {
            if ($active->offered) {
                $this->add($builder, $active);
            }
        }

        return 0 === $builder->count() ? null : $builder->getForm();
    }

    /**
     * @param FormBuilderInterface<mixed> $builder
     */
    private function add(FormBuilderInterface $builder, ActiveFilter $active): void
    {
        $filter = $active->filter;
        // Emptied, a filter with a default must say so in the address (dashboard-filters).
        $options = ['data' => $active->value, 'attr' => null === $filter->default ? [] : ['data-has-default' => 'true']];
        if (FilterType::Record === $filter->type) {
            [$type, $control] = $this->controls->field([
                'type' => ControlType::Relation,
                'url' => $this->urls->generate('record_lookup', ['object' => $filter->object]),
                // Only the record chosen is known here: the browser looks the others up.
                'labels' => static fn (array $ids): array => \in_array($active->value, $ids, true) ? [(string) $active->value => $active->text] : [],
            ], $filter->label);
            $builder->add($filter->name, $type, $options + ['placeholder' => 'dashboard.filter.all'] + $control);

            return;
        }

        $period = FilterType::Period === $filter->type;
        $choices = $period
            ? [...array_column(PeriodPreset::cases(), 'value'), PageFilter::CUSTOM]
            : array_map(strval(...), array_keys($this->filters->choices($filter)));
        $labels = $period ? [] : $this->filters->choices($filter);
        // The label and the options are the dashboard's and the fields' own: only ours are translated.
        $builder->add($filter->name, ChoiceType::class, $options + [
            'label' => $filter->label,
            'translation_domain' => false,
            'required' => false,
            'placeholder' => $this->translator->trans($period ? 'dashboard.filter.always' : 'dashboard.filter.all'),
            'choices' => $choices,
            'choice_label' => fn (string $value): string => $labels[$value] ?? $this->translator->trans('dashboard.period.'.$value),
            'choice_translation_domain' => false,
        ]);
        if ($period) {
            foreach ([$filter->from() => $active->from, $filter->to() => $active->until?->modify('-1 day')] as $name => $day) {
                $builder->add($name, DateType::class, [
                    'label' => $name === $filter->from() ? 'dashboard.filter.from' : 'dashboard.filter.to',
                    'required' => false,
                    'widget' => 'single_text',
                    'input' => 'string',
                    'data' => PageFilter::CUSTOM === $active->value ? $day?->format('Y-m-d') : null,
                ]);
            }
        }
    }
}
