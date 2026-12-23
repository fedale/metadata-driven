<?php

declare(strict_types=1);

namespace App\Module\Record\Contract;

use App\Module\Metadata\Contract\Exception\FormDefinitionNotFound;
use App\Module\Record\Contract\Dto\FormNodeInput;
use App\Module\Record\Contract\Exception\FormValidationFailed;

/**
 * The sheet of a form definition on a page of another module (a portal's sign-up), for a new
 * root record: its controls as HTML, inside the page's own <form> tag, and the data posted from
 * them as the input of FormRecordManagerInterface. The same sheet as /f/<form>/new, with no
 * CSRF token of its own: the page's form carries one.
 */
interface FormSheetsInterface
{
    /** The name the sheet's controls are posted under: the data is $request->request->all(NAME). */
    public const string NAME = 'form';

    /**
     * The data posted as the form's input, through the sheet's controls (their conversions and
     * their own checks).
     *
     * @param array<mixed> $data
     *
     * @throws FormDefinitionNotFound
     * @throws FormValidationFailed   a value the controls refuse, by path
     */
    public function input(string $formName, array $data): FormNodeInput;

    /**
     * The sheet's controls, empty (no data) or filled with the data posted, with the controls'
     * own errors and those of $failure on them.
     *
     * @param array<mixed>|null $data
     *
     * @throws FormDefinitionNotFound
     */
    public function render(string $formName, ?array $data = null, ?FormValidationFailed $failure = null): string;
}
