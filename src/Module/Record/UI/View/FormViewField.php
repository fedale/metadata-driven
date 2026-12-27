<?php

declare(strict_types=1);

namespace App\Module\Record\UI\View;

use Twig\Markup;

/**
 * A field of a record on a form's view: its label and its value, a text or ready HTML; an empty
 * text for no value.
 */
final readonly class FormViewField
{
    public function __construct(
        public string $name,
        public string $label,
        public string|Markup $value,
    ) {
    }
}
