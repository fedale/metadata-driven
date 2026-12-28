<?php

declare(strict_types=1);

namespace App\Module\Record\Application\Reference;

use App\Module\Messaging\Contract\Dto\Reference;
use App\Module\Messaging\Contract\ReferenceKind;
use App\Module\Messaging\Contract\ReferenceProviderInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The objects a message names, for whoever may read their records.
 */
final readonly class ObjectReferences implements ReferenceProviderInterface
{
    public function __construct(
        private ReadableObjects $objects,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function kind(): ReferenceKind
    {
        return ReferenceKind::Object;
    }

    public function search(string $term, int $limit, ?string $within = null): array
    {
        return \array_slice(array_values(array_filter($this->all(), static fn (Reference $object): bool => '' === $term || false !== mb_stripos($object->name, $term))), 0, $limit);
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
        foreach ($this->objects->all() as $id => $object) {
            $all[$id] = new Reference(ReferenceKind::Object, $id, $object->labelPlural, url: $this->urls->generate('record_index', ['object' => $object->name]));
        }

        return $all;
    }
}
