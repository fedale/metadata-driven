<?php

declare(strict_types=1);

namespace App\Module\Record\Application\Reference;

use App\Module\Messaging\Contract\Dto\Reference;
use App\Module\Messaging\Contract\ReferenceKind;
use App\Module\Messaging\Contract\ReferenceProviderInterface;
use App\Module\Metadata\Contract\Dto\ViewKind;
use App\Module\Record\Application\Home\HomePage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The grid views a message names, for whoever may read their object's records. A form view has no
 * page of its own.
 */
final readonly class ViewReferences implements ReferenceProviderInterface
{
    public function __construct(
        private ReadableObjects $objects,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function kind(): ReferenceKind
    {
        return ReferenceKind::View;
    }

    public function search(string $term, int $limit, ?string $within = null): array
    {
        return \array_slice(array_values(array_filter($this->all(), static fn (Reference $view): bool => '' === $term || false !== mb_stripos($view->name, $term))), 0, $limit);
    }

    public function named(array $ids): array
    {
        return array_intersect_key($this->all(), array_flip($ids));
    }

    /**
     * @return array<string, Reference> by id
     */
    private function all(): array
    {
        $all = [];
        foreach ($this->objects->all() as $object) {
            foreach ($object->views as $view) {
                if (ViewKind::Grid === $view->kind) {
                    $link = HomePage::viewLink($object, $view->name);
                    $all[$view->id] = new Reference(ReferenceKind::View, $view->id, $link->label, url: $this->urls->generate($link->route, $link->parameters));
                }
            }
        }

        return $all;
    }
}
