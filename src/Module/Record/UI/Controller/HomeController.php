<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Controller;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Preference\Contract\BrandingInterface;
use App\Module\Record\Application\Home\HomePage;
use App\Module\Record\Application\Home\HomeSection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The Records pages, one per entry of their sidebar: the objects (the home page) and the forms.
 */
final class HomeController extends AbstractController
{
    public function __construct(
        private readonly HomePage $home,
        private readonly AccessCheckerInterface $access,
        private readonly BrandingInterface $branding,
    ) {
    }

    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function objects(): Response
    {
        return $this->page('objects');
    }

    #[Route('/forms', name: 'app_home_forms', methods: ['GET'])]
    public function forms(): Response
    {
        return $this->page('forms');
    }

    /**
     * @param 'objects'|'forms' $current
     */
    private function page(string $current): Response
    {
        $pages = $this->home->build();
        $counts = array_map(self::count(...), $pages);

        return $this->render('record/home.html.twig', [
            'current' => $current,
            'sections' => $pages[$current],
            'counts' => $counts,
            // More than the workspace's threshold: a search box over them.
            'search' => $counts[$current] > $this->branding->current()->searchThreshold(),
            'can_administer' => $this->access->canAdminister(),
        ]);
    }

    /**
     * @param list<HomeSection> $sections
     */
    private static function count(array $sections): int
    {
        return array_sum(array_map(static fn (HomeSection $section): int => \count($section->links), $sections));
    }
}
