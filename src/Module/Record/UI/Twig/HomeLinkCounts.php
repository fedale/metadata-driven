<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Twig;

use App\Module\Record\Application\Home\HomePage;
use Twig\Attribute\AsTwigFunction;

/**
 * How many objects, forms and grid views the Records pages list, for their sidebar on the other pages that
 * show it (the dashboards').
 */
final readonly class HomeLinkCounts
{
    public function __construct(
        private HomePage $home,
    ) {
    }

    /**
     * @return array{objects: int, forms: int, views: int}
     */
    #[AsTwigFunction('home_link_counts')]
    public function counts(): array
    {
        return $this->home->linkCounts();
    }
}
