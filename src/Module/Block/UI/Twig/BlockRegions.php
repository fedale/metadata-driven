<?php

declare(strict_types=1);

namespace App\Module\Block\UI\Twig;

use App\Module\Block\Application\MenuBlock;
use App\Module\Block\Application\Regions;
use App\Module\Block\Application\TextBlock;
use App\Module\Block\Contract\Dto\PageContext;
use App\Module\Block\Domain\Model\Region;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Attribute\AsTwigFunction;

/**
 * The blocks of a region, for the layout to show (templates/base.html.twig, base_sidebar.html.twig).
 */
final readonly class BlockRegions
{
    public function __construct(
        private Regions $regions,
        private RequestStack $requests,
    ) {
    }

    /**
     * @return list<MenuBlock|TextBlock|null> null in the place of what the page adds, in the sidebar only
     */
    #[AsTwigFunction('region_blocks')]
    public function blocks(string $region): array
    {
        $request = $this->requests->getCurrentRequest();
        $route = $request?->attributes->get('_route');
        $parameters = $request?->attributes->get('_route_params');

        return $this->regions->blocks(Region::from($region), new PageContext(
            \is_string($route) ? $route : '',
            self::texts(\is_array($parameters) ? $parameters : []),
            self::texts($request?->query->all() ?? []),
        ));
    }

    /**
     * @param array<mixed> $values
     *
     * @return array<string, string>
     */
    private static function texts(array $values): array
    {
        $texts = [];
        foreach ($values as $name => $value) {
            if (\is_string($value)) {
                $texts[(string) $name] = $value;
            }
        }

        return $texts;
    }
}
