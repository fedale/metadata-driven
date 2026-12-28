<?php

declare(strict_types=1);

namespace App\Module\Dashboard\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Dashboard\Application\DashboardFilters;
use App\Module\Dashboard\Application\Dashboards;
use App\Module\Dashboard\Application\DashboardTiles;
use App\Module\Dashboard\Application\FilterState;
use App\Module\Dashboard\Application\PersonalDashboards;
use App\Module\Dashboard\Application\SharedDashboards;
use App\Module\Dashboard\Application\TileUnavailable;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Model\DashboardDefinition;
use App\Module\Dashboard\Domain\Model\TileDefinition;
use App\Module\Dashboard\Domain\Model\TileType;
use App\Module\Dashboard\UI\Form\DashboardFilterForm;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\String\Slugger\SluggerInterface;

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
        private readonly PersonalDashboards $personal,
        private readonly SharedDashboards $shared,
    ) {
    }

    #[Route('/dashboards', name: 'dashboard_index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('dashboard/index.html.twig', [
            'sections' => $this->dashboards->sections(),
            // Null for who may have none.
            'mine' => $this->personal->available() ? $this->personal->all() : null,
            'shared' => $this->shared->all(),
            'owners' => $this->shared->owners(),
            'has_room' => $this->personal->hasRoom(),
            'can_administer' => $this->access->canAdminister(),
        ]);
    }

    #[Route('/d/{name}', name: 'dashboard_show', requirements: ['name' => Dashboard::ADDRESS], methods: ['GET'])]
    public function show(string $name, Request $request, DashboardFilterForm $form): Response
    {
        $dashboard = $this->openOr404($name);
        $state = $this->filters->read($dashboard, $request->query->all());

        return $this->render('dashboard/show.html.twig', [
            'name' => $name,
            'dashboard' => $dashboard,
            'filters' => $form->create($name, $state)?->createView(),
            'state' => $state,
            'edit_url' => match (true) {
                !$this->mayEdit($name) => null,
                Dashboard::isPersonal($name) => $this->generateUrl('dashboard_mine_edit', ['id' => $name]),
                default => $this->generateUrl('admin_dashboard_edit', ['name' => $name]),
            },
            'share_url' => Dashboard::isPersonal($name) && $this->mayEdit($name) ? $this->generateUrl('dashboard_sharing_show', ['id' => $name]) : null,
            'copy_url' => $this->personal->hasRoom() ? $this->generateUrl('dashboard_mine_new', ['copy' => $name]) : null,
            // One's own, for who manages the model to make the workspace's.
            'promote_url' => Dashboard::isPersonal($name) && $this->mayEdit($name) && $this->access->canAdminister() ? $this->generateUrl('admin_dashboard_new', ['personal' => $name]) : null,
            // Who made it, for one shared with the reader.
            'owner' => Dashboard::isPersonal($name) ? $this->shared->owners()[$name] ?? null : null,
        ]);
    }

    #[Route('/d/{name}/tiles/{number}', name: 'dashboard_tile', requirements: ['name' => Dashboard::ADDRESS, 'number' => Requirement::POSITIVE_INT], methods: ['GET'])]
    public function tile(string $name, int $number, Request $request): Response
    {
        [$tile, $state] = $this->tileOr404($name, $number, $request);
        $content = $reason = null;
        try {
            $content = $this->tiles->show($tile, $state->on($tile->object));
        } catch (TileUnavailable $e) {
            $reason = $e->reason;
        }

        $frame = $request->headers->get('Turbo-Frame', '');

        return $this->render('dashboard/tile.html.twig', [
            // A block's, on any page, or the dashboard's own.
            'frame' => 1 === preg_match('/^block-tile-[a-z0-9-]+$/D', $frame) ? $frame : 'tile-'.$number,
            'name' => $name,
            'number' => $number,
            'tile' => $tile,
            'query' => $state->query(),
            'not_filtered' => $state->active($tile->object, onIt: false),
            'content' => $content,
            'max_exported' => DashboardTiles::MAX_EXPORTED,
            // Why, for who can do something about it: it names objects and fields.
            'reason' => $this->mayEdit($name) ? $reason : null,
        ]);
    }

    /**
     * The records a tile counts, or those of one of its rows, bars, points or slices ("group"),
     * under the page's filters; of a chart's series, those of one of them ("_series", which is no name a
     * filter may have).
     */
    #[Route('/d/{name}/tiles/{number}/records', name: 'dashboard_tile_records', requirements: ['name' => Dashboard::ADDRESS, 'number' => Requirement::POSITIVE_INT], methods: ['GET'])]
    public function records(string $name, int $number, Request $request): Response
    {
        [$tile, $state, $dashboard] = $this->tileOr404($name, $number, $request);
        ['group' => $group, '_series' => $series] = $request->query->all() + ['group' => null, '_series' => null];
        $content = $reason = null;
        try {
            $content = $this->tiles->behind($tile, $state->on($tile->object), \is_string($group) ? $group : null, \is_string($series) ? $series : null);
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
            'reason' => $this->mayEdit($name) ? $reason : null,
        ]);
    }

    /**
     * The rows of a tile to download, under the page's filters. A number has none. "_type" is no name a
     * filter may have, and both are parameters of the address.
     */
    #[Route('/d/{name}/tiles/{number}/export.{_type}', name: 'dashboard_tile_export', requirements: ['name' => Dashboard::ADDRESS, 'number' => Requirement::POSITIVE_INT, '_type' => 'csv|xlsx'], methods: ['GET'])]
    public function export(string $name, int $number, string $_type, Request $request, SluggerInterface $slugger): Response
    {
        [$tile, $state, $dashboard] = $this->tileOr404($name, $number, $request);
        if (TileType::Number === $tile->type) {
            throw $this->createNotFoundException(\sprintf('The tile %d of "%s" has no rows to export.', $number, $name));
        }
        try {
            $sheet = $this->tiles->sheet($tile, $state->on($tile->object));
        } catch (TileUnavailable $e) {
            throw $this->createNotFoundException(\sprintf('The tile %d of "%s" is not available.', $number, $name), $e);
        }
        $title = $slugger->slug($tile->label)->lower()->toString();
        // The id of a dashboard of one's own says nothing to who finds the file.
        $page = Dashboard::isPersonal($name) ? $slugger->slug($dashboard->label)->lower()->toString() : $name;
        $file = \sprintf('%s-%s.%s', '' === $page ? 'dashboard' : $page, '' === $title ? $number : $title, $_type);

        return new Response('csv' === $_type ? $sheet->toCsv() : $sheet->toXlsx(), headers: [
            'Content-Type' => 'csv' === $_type ? 'text/csv; charset=UTF-8' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $file),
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

    /** Whether the reader is who writes it: their own, or the workspace's for who manages the model. */
    private function mayEdit(string $name): bool
    {
        return Dashboard::isPersonal($name) ? null !== $this->personal->find($name) : $this->access->canAdminister();
    }

    private function openOr404(string $name): DashboardDefinition
    {
        return $this->dashboards->open($name) ?? throw $this->createNotFoundException(\sprintf('There is no dashboard "%s" for you.', $name));
    }
}
