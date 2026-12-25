<?php

declare(strict_types=1);

namespace App\Module\Dashboard\Application;

use App\Module\Dashboard\Domain\Repository\DashboardRepository;
use App\Module\Metadata\Contract\Dto\Navigation\NavigationItemKind;
use App\Module\Metadata\Contract\NavigationTargetsInterface;
use App\Module\Metadata\Contract\TranslatableTextsInterface;

/**
 * The dashboards of the workspace, for what Metadata does with them: their texts among those one
 * translates, themselves among what a section of the navigation lists.
 */
final readonly class DashboardsInMetadata implements NavigationTargetsInterface, TranslatableTextsInterface
{
    public function __construct(
        private DashboardRepository $repository,
        private Dashboards $dashboards,
    ) {
    }

    public function kind(): NavigationItemKind
    {
        return NavigationItemKind::Dashboard;
    }

    public function names(): array
    {
        $names = [];
        foreach ($this->repository->all() as $dashboard) {
            $names[$dashboard->id] = $dashboard->name;
        }

        return $names;
    }

    public function texts(): array
    {
        $texts = [];
        foreach ($this->repository->all() as $dashboard) {
            foreach (DashboardTexts::of($dashboard->name, $this->dashboards->definition($dashboard)) as $key => $text) {
                $texts[$key] = ['group' => 'Dashboard '.$dashboard->name, 'source' => $text];
            }
        }

        return $texts;
    }
}
