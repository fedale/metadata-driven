<?php

declare(strict_types=1);

namespace App\Module\Record\Application;

use App\Module\Access\Contract\AccessCheckerInterface;
use App\Module\Access\Contract\RecordAction;
use App\Module\Metadata\Contract\Dto\FormDefinitionDto;
use App\Module\Metadata\Contract\MetadataRegistryInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * The forms whose view (/f/<form>/<id>) shows a record of an object: those about that object,
 * for whoever may read the records of every object they touch.
 */
final readonly class FormPages
{
    public function __construct(
        // The labels in the user's language.
        #[Target('localizedMetadata')]
        private MetadataRegistryInterface $metadata,
        private AccessCheckerInterface $access,
    ) {
    }

    /**
     * @return list<FormDefinitionDto>
     */
    public function of(string $objectName): array
    {
        return array_values(array_filter(
            $this->metadata->allForms(),
            fn (FormDefinitionDto $form): bool => $form->root->object === $objectName && array_all(
                $form->root->objects(),
                fn (string $object): bool => $this->access->canRecords($object, RecordAction::Read),
            ),
        ));
    }
}
