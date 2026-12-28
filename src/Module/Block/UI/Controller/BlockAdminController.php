<?php

declare(strict_types=1);

namespace App\Module\Block\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Block\Application\BlockAdministration;
use App\Module\Block\Application\Blocks;
use App\Module\Block\Application\BlockUses;
use App\Module\Block\Application\Layouts;
use App\Module\Block\Application\WorkspaceBlocks;
use App\Module\Block\Domain\Model\Area;
use App\Module\Block\Domain\Model\Region;
use App\Shared\Message\MessageTranslator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Blocks, in the admin (docs/admin.md): the blocks there are and where each is, then the layout, where
 * each region of the page takes its own. Every change is a small form, posted here with its action.
 */
#[Route('/admin/blocks', name: 'admin_block_')]
final class BlockAdminController extends AbstractController
{
    private const string CSRF = 'blocks';

    /** The blocks that lead to this page: without either, only its address does. */
    private const array WAYS_HERE = ['manage', 'shortcuts'];

    public function __construct(
        private readonly Blocks $blocks,
        private readonly BlockAdministration $administration,
        private readonly WorkspaceBlocks $own,
        private readonly BlockUses $uses,
        private readonly MessageTranslator $messages,
        private readonly Layouts $layouts,
        private readonly AccessCheckerInterface $access,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyUnlessAdministrator();
        $own = $this->administration->all();
        $blocks = [];
        foreach ($this->labels() as $key => $label) {
            $blocks[] = [
                'label' => $label,
                'name' => isset($own[$key]) ? $own[$key]->name : $key,
                'own' => isset($own[$key]),
                'places' => $this->layouts->placesOf($key),
                'uses' => $this->messages->transAll($this->uses->of(isset($own[$key]) ? $own[$key]->name : $key)),
            ];
        }

        return $this->render('admin/blocks.html.twig', ['blocks' => $blocks]);
    }

    #[Route('/layout', name: 'layout', methods: ['GET'])]
    public function layout(Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $area = Area::tryFrom($request->query->getString('area', Area::Every->value)) ?? throw $this->createNotFoundException('Unknown area.');
        $labels = $this->labels();
        $tiles = $this->own->tiles();
        $regions = [];
        $reachable = false;
        foreach (Region::cases() as $region) {
            $placed = $this->layouts->of($region, $area);
            $reachable = $reachable || [] !== array_intersect(self::WAYS_HERE, $placed);
            $regions[$region->value] = [
                'placed' => $placed,
                'available' => array_diff_key($labels, array_flip([...$placed, ...$region->hasRoom() ? [] : $tiles])),
                'chosen' => $this->layouts->isChosen($region, $area),
            ];
        }

        return $this->render('admin/block_layout.html.twig', [
            'area' => $area->value,
            'areas' => array_column(Area::cases(), 'value'),
            'regions' => $regions,
            'labels' => $labels,
            'reachable' => $reachable,
            'page_place' => Layouts::PAGE,
            'csrf' => self::CSRF,
        ]);
    }

    #[Route('/layout', name: 'layout_change', methods: ['POST'])]
    public function change(Request $request): Response
    {
        $this->denyUnlessAdministrator();
        $input = $request->request;
        $area = Area::tryFrom($input->getString('area')) ?? throw $this->createNotFoundException('Unknown area.');
        $back = $this->redirectToRoute('admin_block_layout', Area::Every === $area ? [] : ['area' => $area->value], Response::HTTP_SEE_OTHER);
        if (!$this->isCsrfTokenValid(self::CSRF, $input->getString('_token'))) {
            $this->addFlash('error', $this->translator->trans('admin.form_expired'));

            return $back;
        }
        if ('reset' === $input->getString('action')) {
            $this->layouts->forgetAll();
            $this->addFlash('success', $this->translator->trans('admin.blocks.reset_done'));

            return $back;
        }

        $region = Region::tryFrom($input->getString('region')) ?? throw $this->createNotFoundException('Unknown region.');
        $block = $input->getString('block');
        match ($input->getString('action')) {
            'place' => $this->layouts->place($region, $area, isset($this->labels()[$block]) && ($region->hasRoom() || !\in_array($block, $this->own->tiles(), true)) ? $block : throw $this->createNotFoundException('Unknown block.')),
            'remove' => $this->layouts->remove($region, $area, $block),
            'up' => $this->layouts->move($region, $area, $block, -1),
            'down' => $this->layouts->move($region, $area, $block, 1),
            'forget' => $this->layouts->forget($region, $area),
            default => throw $this->createNotFoundException('Unknown action.'),
        };
        $this->addFlash('success', $this->translator->trans('admin.blocks.saved'));

        return $back;
    }

    /**
     * @return array<string, string> by name, the workspace's own by id, in the order of the labels
     */
    private function labels(): array
    {
        $labels = $this->own->labels();
        foreach ($this->blocks->all() as $name => $provider) {
            $labels[$name] = $provider->info()->label;
        }
        natcasesort($labels);

        return $labels;
    }

    private function denyUnlessAdministrator(): void
    {
        if (!$this->access->canAdminister()) {
            throw $this->createAccessDeniedException('No permission to arrange the blocks.');
        }
    }
}
