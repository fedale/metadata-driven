<?php

declare(strict_types=1);

namespace App\Module\Metadata\Contract;

/**
 * The texts of TranslatableTextsInterface in the user's language, for the module that shows them.
 */
interface LocalizedTextsInterface
{
    /**
     * @param string $default the text as written, shown where there is no translation
     */
    public function text(string $key, string $default): string;
}
