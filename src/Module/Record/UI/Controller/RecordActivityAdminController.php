<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\Permissions;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Preference\Contract\FormatsInterface;
use App\Module\Record\Application\Activity\ActivityGridSource;
use App\Module\Record\Application\Activity\RecordActors;
use App\Module\Record\Contract\Dto\RecordActivityPath;
use App\Module\Record\Contract\Event\RecordWriteAction;
use Fedale\GridviewBundle\Column\Config\DatetimeColumn;
use Fedale\GridviewBundle\Column\Config\SelectColumn;
use Fedale\GridviewBundle\Column\Config\TextColumn;
use Fedale\GridviewBundle\Contract\SearchModelInterface;
use Fedale\GridviewBundle\Grid\GridviewBuilderFactory;
use Fedale\GridviewBundle\Sort\Sort;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Markup;

/**
 * The activity of the workspace's records (docs/history.md), for whoever holds admin.history:
 * every object's writes, newest first, filtered by object, action, path, person and time, each
 * leading to its record's history. As its reader may read it: the objects and the fields they
 * may not read are left out (ActivityGridSource). Read-only: the lines are deleted by
 * record-activity:gc only.
 */
final class RecordActivityAdminController extends AbstractController
{
    public const string GRID_ID = 'record_activity';

    public function __construct(
        private readonly GridviewBuilderFactory $builders,
        private readonly SearchModelInterface $searchModel,
        private readonly ActivityGridSource $source,
        private readonly AccessCheckerInterface $access,
        // The labels in the reader's language.
        #[Target('localizedMetadata')]
        private readonly MetadataRegistryInterface $metadata,
        private readonly FormatsInterface $formats,
        private readonly TranslatorInterface $translator,
        private readonly RecordActors $actors,
    ) {
    }

    #[Route('/admin/history', name: 'admin_history', methods: ['GET'])]
    public function index(): Response
    {
        if (!$this->access->holds(Permissions::HISTORY)) {
            throw $this->createAccessDeniedException('No permission to see the history of the records.');
        }
        $formats = $this->formats->current();
        $objects = [];
        foreach ($this->metadata->allObjects() as $object) {
            if ($this->access->canRecords($object->name, RecordAction::Read)) {
                $objects[$object->labelSingular] = $object->name;
            }
        }
        $actions = [];
        foreach (RecordWriteAction::cases() as $action) {
            $actions[$this->translator->trans('record.history.action.'.$action->value)] = $action->value;
        }
        $paths = [];
        foreach (RecordActivityPath::cases() as $path) {
            $paths[$this->translator->trans('record.history.paths.'.$path->value)] = $path->value;
        }

        return $this->builders->createGridviewBuilder()
            ->setId(self::GRID_ID)
            // The grids' settings are for the records.
            ->setUiSettingsScope(null)
            // Must precede setColumns(): column filters are registered on the search model.
            ->setSearchModel($this->searchModel)
            ->setDataProvider([
                'dataSource' => $this->source,
                // Required by the bundle, unused by the source: there is one activity.
                'model' => 'record_activity',
                'identifier' => 'id',
                'pagination' => ['defaultPageSize' => 50],
                'sort' => ['default' => ['at' => Sort::DESC]],
            ])
            ->setColumns([
                DatetimeColumn::new('at')->label($this->translator->trans('record.history.admin.at'))
                    ->value(static fn (array $row): string => $row['at'] instanceof \DateTimeInterface ? $formats->dateTime($row['at']) : '')
                    ->filterDate(),
                SelectColumn::new('object')->label($this->translator->trans('record.history.admin.object'))->choices($objects)
                    ->value(static fn (array $row): string => \is_string($row['objectLabel'] ?? null) ? $row['objectLabel'] : ''),
                TextColumn::new('record')->label($this->translator->trans('record.history.admin.record'))->notSortable()
                    ->value(fn (array $row): Markup => $this->recordLink($row)),
                SelectColumn::new('action')->label($this->translator->trans('record.history.admin.action'))->choices($actions),
                TextColumn::new('fields')->label($this->translator->trans('record.history.admin.fields'))->notSortable()
                    ->value(static fn (array $row): string => \is_array($row['fields'] ?? null) ? implode(', ', array_map(static fn (mixed $label): string => \is_string($label) ? $label : '', $row['fields'])) : ''),
                TextColumn::new('actor')->label($this->translator->trans('record.history.admin.actor'))->filterText()
                    // By name (a portal user by their record); the filter still matches the identifier kept.
                    ->value(fn (array $row): string => $this->actors->label(\is_string($row['actor'] ?? null) ? $row['actor'] : null) ?? $this->translator->trans('record.history.no_one')),
                SelectColumn::new('path')->label($this->translator->trans('record.history.admin.path'))->choices($paths),
                TextColumn::new('pathLabel')->label($this->translator->trans('record.history.admin.path_label'))->filterText()->notSortable()
                    ->value(fn (array $row): string => \is_string($row['pathLabel'] ?? null) ? $row['pathLabel'] : ('cascade' === ($row['path'] ?? null) ? $this->translator->trans('record.history.value.hidden') : '')),
            ])
            ->setOptions([
                'display' => [
                    'title' => $this->translator->trans('record.history.admin.title'),
                    'layout' => ['toolbar' => '{globalSearch} {filterSubmit} {spacer} {columnVisibility}'],
                ],
                'behavior' => ['globalSearch' => ['actor', 'pathLabel']],
                'integration' => ['routeName' => 'admin_history'],
            ])
            ->renderGridview()
            ->renderGrid('record/admin_history.html.twig');
    }

    /**
     * The record by its label, leading to its history; one deleted since by its id, unlinked.
     *
     * @param array<mixed> $row
     */
    private function recordLink(array $row): Markup
    {
        $id = \is_string($row['recordId'] ?? null) ? $row['recordId'] : '';
        $label = $row['recordLabel'] ?? null;
        if (!\is_string($label)) {
            return new Markup(\sprintf('<span class="gv-muted">%s</span>', htmlspecialchars($this->translator->trans('record.history.admin.deleted', ['%id%' => $id]))), 'UTF-8');
        }

        return new Markup(\sprintf(
            '<a href="%s">%s</a>',
            htmlspecialchars($this->generateUrl('record_history', ['object' => \is_string($row['object'] ?? null) ? $row['object'] : '', 'id' => $id])),
            htmlspecialchars('' === $label ? $id : $label),
        ), 'UTF-8');
    }
}
