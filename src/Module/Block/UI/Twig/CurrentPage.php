<?php

declare(strict_types=1);

namespace App\Module\Block\UI\Twig;

use App\Module\Block\Contract\Dto\PageContext;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The page being shown, for its blocks to mark where one is.
 */
final readonly class CurrentPage
{
    public function __construct(
        private RequestStack $requests,
    ) {
    }

    public function context(): PageContext
    {
        $request = $this->requests->getCurrentRequest();
        $route = $request?->attributes->get('_route');
        $parameters = $request?->attributes->get('_route_params');

        return new PageContext(
            \is_string($route) ? $route : '',
            self::texts(\is_array($parameters) ? $parameters : []),
            self::texts($request?->query->all() ?? []),
        );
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
