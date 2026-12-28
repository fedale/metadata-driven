<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Grid;

use App\Module\Metadata\Contract\Dto\ObjectDefinitionDto;
use App\Module\Metadata\Contract\Dto\ViewDefinitionDto;
use App\Module\Metadata\Contract\Dto\ViewKind;
use Fedale\GridviewBundle\UiSettings\GridDescriptor;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Describes the grids of an object to the form of its settings, one scope for all its views.
 */
final class RecordGridDescriptors
{
    public function __construct(
        private readonly RecordGridFactory $grids,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function describe(ObjectDefinitionDto $object): GridDescriptor
    {
        $options = $this->grids->options($object, $object->view(ViewKind::Grid));
        $map = [];
        $pinning = [];
        foreach ($object->views as $view) {
            if (ViewKind::Grid !== $view->kind) {
                continue;
            }
            // What any of the views offers may be set: one without it (a board) skips the value.
            $map += $this->renderers($object, $view);
            foreach (array_keys(RecordGridFactory::pinnedSettings($view)) as $setting) {
                $pinning[$setting][] = ucfirst(str_replace('_', ' ', $view->name));
            }
        }
        if ([] !== $map) {
            $options['display'] = ['renderer' => ['map' => $map]] + (\is_array($options['display'] ?? null) ? $options['display'] : []);
        }

        return new GridDescriptor(
            RecordGridFactory::settingsScope($object),
            $object->labelPlural,
            $options,
            // A value saved here does nothing on those views: said, or it would seem lost.
            array_map(fn (array $views): string => $this->translator->trans('record.grid_settings.set_by_view', ['%views%' => implode(', ', $views)]), $pinning),
        );
    }

    /**
     * @return array<string, mixed> the renderers the view offers, with their options
     */
    private function renderers(ObjectDefinitionDto $object, ViewDefinitionDto $view): array
    {
        $display = $this->grids->options($object, $view)['display'] ?? null;
        $renderer = \is_array($display) ? ($display['renderer'] ?? null) : null;
        /** @var array<string, mixed> $map keyed by renderer */
        $map = \is_array($renderer) && \is_array($renderer['map'] ?? null) ? $renderer['map'] : [];

        return $map;
    }
}
