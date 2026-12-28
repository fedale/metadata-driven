<?php

declare(strict_types=1);

namespace App\Module\Dashboard\UI\Block;

use App\Module\Block\Contract\BlockTargetsInterface;
use App\Module\Block\Contract\Dto\Current;
use App\Module\Block\Contract\Dto\MenuItem;
use App\Module\Block\Contract\Dto\PageContext;
use App\Module\Block\Contract\TargetKind;
use App\Module\Dashboard\Application\Dashboards;
use App\Module\Dashboard\Domain\Repository\DashboardRepository;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * For the menus of the workspace: its dashboards, each for whoever may open it, and the page that
 * lists them.
 */
final readonly class DashboardTargets implements BlockTargetsInterface
{
    private const string PAGE = 'dashboards';

    public function __construct(
        private DashboardRepository $repository,
        private Dashboards $dashboards,
        private TranslatorInterface $translator,
    ) {
    }

    public function names(TargetKind $kind): array
    {
        if (TargetKind::Page === $kind) {
            return [self::PAGE => $this->translator->trans('dashboard.title')];
        }
        $names = [];
        foreach (TargetKind::Dashboard === $kind ? $this->repository->all() : [] as $dashboard) {
            $names[$dashboard->name] = $this->dashboards->definition($dashboard)->label;
        }

        return $names;
    }

    public function links(TargetKind $kind, array $names, PageContext $page): array
    {
        if (TargetKind::Page === $kind && \in_array(self::PAGE, $names, true)) {
            return [self::PAGE => new MenuItem($this->translator->trans('dashboard.title'), 'dashboard_index', current: Current::when(false, $page->is('dashboard_index')))];
        }
        $links = [];
        foreach (TargetKind::Dashboard === $kind ? array_intersect_key($this->dashboards->visible(), array_flip($names)) : [] as $name => $dashboard) {
            $links[$name] = new MenuItem($dashboard->label, 'dashboard_show', ['name' => $name], current: Current::when(false, $page->is('dashboard_show') && $name === ($page->parameters['name'] ?? null)));
        }

        return $links;
    }
}
