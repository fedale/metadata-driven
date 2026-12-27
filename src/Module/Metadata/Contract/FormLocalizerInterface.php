<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract;

use App\Module\Metadata\Contract\Dto\FormDefinitionDto;

/**
 * A form that is not saved (MetadataManagerInterface::readForm()) in the user's language: the
 * {t:name} tokens of its layouts become their texts. Its labels stay as written, since only a saved
 * form has translations; a saved one comes localized from the localized registry.
 */
interface FormLocalizerInterface
{
    public function localize(FormDefinitionDto $form): FormDefinitionDto;
}
