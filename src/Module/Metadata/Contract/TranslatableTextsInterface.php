<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract;

/**
 * Port implemented by a module whose own definitions hold texts shown to the users (the
 * dashboards), so that they are translated as the labels of the metadata are: listed among them
 * (MetadataTranslationsInterface), set by MetadataManagerInterface::translate(), carried by
 * packages. The module reads them back with LocalizedTextsInterface.
 *
 * Implementations are tagged "app.translatable_texts" automatically (config/services.yaml).
 */
interface TranslatableTextsInterface
{
    /**
     * The texts in the default language, under keys no other module uses (TranslationKey).
     *
     * @return array<string, array{group: string, source: string}> by key; the group is where a
     *                                                             text is listed with the others of
     *                                                             the same definition
     */
    public function texts(): array;
}
