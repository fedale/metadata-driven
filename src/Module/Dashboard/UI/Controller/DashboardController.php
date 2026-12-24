<?php

declare(strict_types=1);

namespace App\Module\Dashboard\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Dashboard\Application\Dashboards;
use App\Module\Dashboard\Application\DashboardTiles;
use App\Module\Dashboard\Application\TileUnavailable;
use App\Module\Dashboard\Domain\Model\Dashboard;
use App\Module\Dashboard\Domain\Model\DashboardDefinition;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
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
    public function show(string $name): Response
    {
        return $this->render('dashboard/show.html.twig', [
            'name' => $name,
            'dashboard' => $this->openOr404($name),
            'can_administer' => $this->access->canAdminister(),
        ]);
    }

    #[Route('/d/{name}/tiles/{number}', name: 'dashboard_tile', requirements: ['name' => Dashboard::NAME, 'number' => Requirement::POSITIVE_INT], methods: ['GET'])]
    public function tile(string $name, int $number): Response
    {
        $tile = $this->openOr404($name)->tile($number) ?? throw $this->createNotFoundException(\sprintf('The dashboard "%s" has no tile %d.', $name, $number));
        $content = $reason = null;
        try {
            $content = $this->tiles->show($tile);
        } catch (TileUnavailable $e) {
            $reason = $e->reason;
        }

        return $this->render('dashboard/tile.html.twig', [
            'name' => $name,
            'number' => $number,
            'tile' => $tile,
            'content' => $content,
            // Why, for who can do something about it: it names objects and fields.
            'reason' => $this->access->canAdminister() ? $reason : null,
        ]);
    }

    private function openOr404(string $name): DashboardDefinition
    {
        return $this->dashboards->open($name) ?? throw $this->createNotFoundException(\sprintf('There is no dashboard "%s" for you.', $name));
    }
}
