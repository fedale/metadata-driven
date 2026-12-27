<?php

declare(strict_types=1);

namespace App\Module\Metadata\Application\Registry;

use App\Module\Metadata\Contract\Dto\FormDefinitionDto;
use App\Module\Metadata\Contract\Dto\FormNodeDto;
use App\Module\Metadata\Domain\Model\FormDefinition;
use App\Module\Metadata\Domain\Repository\FormDefinitionRepository;

/**
 * Builds the forms of the snapshot from storage, without any caching.
 */
final class FormSnapshotLoader
{
    public function __construct(
        private readonly FormDefinitionRepository $forms,
    ) {
    }

    /**
     * @return array<string, FormDefinitionDto> keyed by form name
     */
    public function load(): array
    {
        $snapshot = [];
        foreach ($this->forms->findAll() as $form) {
            $snapshot[$form->getName()] = $this->mapForm($form);
        }

        return $snapshot;
    }

    private function mapForm(FormDefinition $form): FormDefinitionDto
    {
        return new FormDefinitionDto(
            $form->getId()->toRfc4122(),
            $form->getName(),
            $form->getLabel(),
            FormNodeDto::fromCompiled($form->getDefinition()),
            $form->getSource(),
        );
    }
}
