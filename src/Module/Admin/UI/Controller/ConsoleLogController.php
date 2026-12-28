<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Controller;

use App\Module\Admin\Application\SystemLog\SystemAdminLogSource;
use App\Module\Preference\Contract\FormatsInterface;
use Fedale\GridviewBundle\Column\Config\DatetimeColumn;
use Fedale\GridviewBundle\Column\Config\SelectColumn;
use Fedale\GridviewBundle\Column\Config\TextColumn;
use Fedale\GridviewBundle\Contract\SearchModelInterface;
use Fedale\GridviewBundle\Grid\GridviewBuilderFactory;
use Fedale\GridviewBundle\Sort\Sort;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The system admins' log on the console (its system admins, security.yaml): every line of
 * core.system_admin_log, the newest first, filtered and searched (docs/workspaces.md, "The system
 * console"). Read-only: the lines are deleted by system-log:gc only.
 */
final class ConsoleLogController extends AbstractController
{
    public const string GRID_ID = 'console_log';

    public function __construct(
        private readonly GridviewBuilderFactory $builders,
        private readonly SearchModelInterface $searchModel,
        private readonly SystemAdminLogSource $source,
        private readonly FormatsInterface $formats,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/console/log', name: 'console_log', methods: ['GET'])]
    public function index(): Response
    {
        $formats = $this->formats->current();
        $outcomes = [];
        foreach (SystemAdminLogSource::OUTCOMES as $outcome) {
            $outcomes[$this->translator->trans('console.log.outcome_'.$outcome)] = $outcome;
        }

        return $this->builders->createGridviewBuilder()
            ->setId(self::GRID_ID)
            // The grids' settings are for the records.
            ->setUiSettingsScope(null)
            // Must precede setColumns(): column filters are registered on the search model.
            ->setSearchModel($this->searchModel)
            ->setDataProvider([
                'dataSource' => $this->source,
                // Required by the bundle, unused by the source: there is one log.
                'model' => 'system_admin_log',
                'identifier' => 'id',
                'pagination' => ['defaultPageSize' => 50],
                'sort' => ['default' => ['at' => Sort::DESC]],
            ])
            ->setColumns([
                DatetimeColumn::new('at')->label($this->translator->trans('console.log.at'))
                    ->value(static fn (array $row): string => $row['at'] instanceof \DateTimeInterface ? $formats->dateTime($row['at']) : '')
                    ->filterDate(),
                TextColumn::new('actor')->label($this->translator->trans('console.log.actor'))->filterText(),
                TextColumn::new('action')->label($this->translator->trans('console.log.action'))->filterText(),
                TextColumn::new('workspace')->label($this->translator->trans('console.log.workspace'))->filterText(),
                SelectColumn::new('outcome')->label($this->translator->trans('console.log.outcome'))->choices($outcomes),
                TextColumn::new('details')->label($this->translator->trans('console.log.details'))->notSortable()
                    ->value(static fn (array $row): string => self::summary($row)),
            ])
            ->setOptions([
                'display' => [
                    'title' => $this->translator->trans('console.log.title'),
                    'layout' => ['toolbar' => '{globalSearch} {filterSubmit} {spacer} {columnVisibility}'],
                ],
                'behavior' => ['globalSearch' => ['actor', 'action', 'workspace']],
                'integration' => ['routeName' => 'console_log'],
            ])
            ->renderGridview()
            ->renderGrid('console/log.html.twig');
    }

    /**
     * What was acted on and what changed, then where from: "email: anna@example.com · name: Acme
     * Corp · 203.0.113.7".
     *
     * @param array<mixed> $row
     */
    private static function summary(array $row): string
    {
        $parts = [];
        foreach ([...self::map($row['subject'] ?? null), ...self::map($row['details'] ?? null)] as $key => $value) {
            $parts[] = $key.': '.(\is_scalar($value) ? (string) $value : (string) json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
        }
        $source = self::map($row['source'] ?? null);
        if (\is_string($source['ip'] ?? null)) {
            $parts[] = $source['ip'];
        } elseif (\is_string($source['osUser'] ?? null)) {
            $parts[] = 'cli '.$source['osUser'].(\is_string($source['host'] ?? null) ? '@'.$source['host'] : '');
        }

        return implode(' · ', $parts);
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(mixed $value): array
    {
        $map = [];
        foreach (\is_array($value) ? $value : [] as $key => $item) {
            $map[(string) $key] = $item;
        }

        return $map;
    }
}
