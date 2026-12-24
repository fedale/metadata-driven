<?php

declare(strict_types=1);

namespace App\Module\Dashboard\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Dashboard\Application\DashboardFilters;
use App\Module\Dashboard\Application\Dashboards;
use App\Module\Dashboard\Application\DashboardTiles;
use App\Module\Dashboard\Application\FilterState;
use App\Module\Dashboard\Application\TileUnavailable;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Model\DashboardDefinition;
use App\Module\Dashboard\Domain\Model\TileDefinition;
use App\Module\Dashboard\UI\Form\DashboardFilterForm;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;

/**
 * The dashboards one may see, and each with its tiles: the page holds a frame for each tile, which
 * loads on its own, so that a slow one holds back no other.
 */
final class DashboardController extends AbstractController
{
    public function __construct(
        private readonly Dashboards $dashboards,
        private readonly DashboardTiles $tiles,
        private readonly DashboardFilters $filters,
        private readonly AccessCheckerInterface $access,
    ) {
    }

    #[Route('/dashboards', name: 'dashboard_index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('dashboard/index.html.twig', [
            'dashboards' => $this->dashboards->visible(),
            'can_administer' => $this->access->canAdminister(),
        ]);
    }

    #[Route('/d/{name}', name: 'dashboard_show', requirements: ['name' => Dashboard::NAME], methods: ['GET'])]
    public function show(string $name, Request $request, DashboardFilterForm $form): Response
    {
        $dashboard = $this->openOr404($name);
        $state = $this->filters->read($dashboard, $request->query->all());

        return $this->render('dashboard/show.html.twig', [
            'name' => $name,
            'dashboard' => $dashboard,
            'filters' => $form->create($name, $state)?->createView(),
            'state' => $state,
            'can_administer' => $this->access->canAdminister(),
        ]);
    }

    #[Route('/d/{name}/tiles/{number}', name: 'dashboard_tile', requirements: ['name' => Dashboard::NAME, 'number' => Requirement::POSITIVE_INT], methods: ['GET'])]
    public function tile(string $name, int $number, Request $request): Response
    {
        [$tile, $state] = $this->tileOr404($name, $number, $request);
        $content = $reason = null;
        try {
            $content = $this->tiles->show($tile, $state->on($tile->object));
        } catch (TileUnavailable $e) {
            $reason = $e->reason;
        }

        return $this->render('dashboard/tile.html.twig', [
            'name' => $name,
            'number' => $number,
            'tile' => $tile,
            'query' => $state->query(),
            'not_filtered' => $state->active($tile->object, onIt: false),
            'content' => $content,
            // Why, for who can do something about it: it names objects and fields.
            'reason' => $this->access->canAdminister() ? $reason : null,
        ]);
    }

    /**
     * The records a tile counts, or those of one of its rows, bars, points or slices ("group"),
     * under the page's filters.
     */
    #[Route('/d/{name}/tiles/{number}/records', name: 'dashboard_tile_records', requirements: ['name' => Dashboard::NAME, 'number' => Requirement::POSITIVE_INT], methods: ['GET'])]
    public function records(string $name, int $number, Request $request): Response
    {
        [$tile, $state, $dashboard] = $this->tileOr404($name, $number, $request);
        $group = $request->query->all()['group'] ?? null;
        $content = $reason = null;
        try {
            $content = $this->tiles->behind($tile, $state->on($tile->object), \is_string($group) ? $group : null);
        } catch (TileUnavailable $e) {
            $reason = $e->reason;
        }

        return $this->render('dashboard/records.html.twig', [
            'name' => $name,
            'dashboard' => $dashboard,
            'tile' => $tile,
            'query' => $state->query(),
            'filters' => $state->active($tile->object),
            'content' => $content,
            'reason' => $this->access->canAdminister() ? $reason : null,
        ]);
    }

    /**
     * @return array{TileDefinition, FilterState, DashboardDefinition}
     */
    private function tileOr404(string $name, int $number, Request $request): array
    {
        $dashboard = $this->openOr404($name);
        $tile = $dashboard->tile($number) ?? throw $this->createNotFoundException(\sprintf('The dashboard "%s" has no tile %d.', $name, $number));

        return [$tile, $this->filters->read($dashboard, $request->query->all()), $dashboard];
    }

    private function openOr404(string $name): DashboardDefinition
    {
        return $this->dashboards->open($name) ?? throw $this->createNotFoundException(\sprintf('There is no dashboard "%s" for you.', $name));
    }
}
