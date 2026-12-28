<?php

declare(strict_types=1);

namespace App\Module\Admin\UI\Twig;

use App\Module\Metadata\Contract\MetadataRegistryInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Twig\Attribute\AsTwigFunction;

/**
 * The objects whose texts the admin translates, for the Translations entry of the admin's
 * sidebar (templates/admin/_sidebar.html.twig): name => plural label in the user's language,
 * in the order of the labels.
 */
final class TranslatableObjects
{
    public function __construct(
        #[Target('localizedMetadata')]
        private readonly MetadataRegistryInterface $metadata,
    ) {
    }

    /**
     * @return array<string, string>
     */
    #[AsTwigFunction('translatable_objects')]
    public function all(): array
    {
        $objects = [];
        foreach ($this->metadata->allObjects() as $object) {
            $objects[$object->name] = $object->labelPlural;
        }
        natcasesort($objects);

        return $objects;
    }
}
