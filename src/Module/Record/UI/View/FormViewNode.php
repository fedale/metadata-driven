<?php

declare(strict_types=1);

namespace App\Module\Record\UI\View;

use App\Module\Metadata\Contract\Dto\FormNodeDto;

/**
 * A record on a form's view: the fields its node shows, and the records of its sections.
 */
final readonly class FormViewNode
{
    /**
     * @param array<string, FormViewField>      $fields   by name, in the order of the form
     * @param array<string, list<FormViewNode>> $sections by section name: the rows, or the one
     *                                                    record of a one-to-one section, if any
     */
    public function __construct(
        public FormNodeDto $node,
        public array $fields,
        public array $sections,
    ) {
    }
}
