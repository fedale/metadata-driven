<?php

declare(strict_types=1);

namespace App\Module\Record\UI\Form;

use App\Module\Metadata\Contract\MetadataRegistryInterface;
use App\Module\Record\Contract\Dto\FormNodeInput;
use App\Module\Record\Contract\Exception\FormValidationFailed;
use App\Module\Record\Contract\FormSheetsInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Form\FormInterface;
use Twig\Environment;

/**
 * FormSheetsInterface over the form pages' own factory and macros (form/_node.html.twig).
 */
final class FormSheets implements FormSheetsInterface
{
    public function __construct(
        private readonly FormDefinitionFormFactory $forms,
        // The labels in the user's language.
        #[Target('localizedMetadata')]
        private readonly MetadataRegistryInterface $metadata,
        private readonly Environment $twig,
    ) {
    }

    public function input(string $formName, array $data): FormNodeInput
    {
        $definition = $this->metadata->getForm($formName);
        $sheet = $this->forms->create($definition, null, csrf: false);
        $sheet->submit($data);
        if (!$sheet->isValid()) {
            throw new FormValidationFailed(self::errors($sheet));
        }

        return $this->forms->input($definition->root, $sheet->getData());
    }

    public function render(string $formName, ?array $data = null, ?FormValidationFailed $failure = null): string
    {
        $definition = $this->metadata->getForm($formName);
        $sheet = $this->forms->create($definition, null, csrf: false);
        if (null !== $data) {
            $sheet->submit($data);
        }
        if (null !== $failure) {
            $this->forms->addErrors($sheet, $failure);
        }

        return $this->twig->render('form/sheet_controls.html.twig', ['form' => $sheet->createView(), 'root' => $definition->root]);
    }

    /**
     * The controls' errors by path ("values.city", "sections.phones.0.values.number"), the path
     * RecordFormFactory::errorTarget() puts them back on.
     *
     * @param FormInterface<array<string, mixed>> $sheet
     *
     * @return array<string, list<string>>
     */
    private static function errors(FormInterface $sheet): array
    {
        $errors = [];
        foreach ($sheet->getErrors(true) as $error) {
            $names = [];
            for ($form = $error->getOrigin(); null !== $form && null !== $form->getParent(); $form = $form->getParent()) {
                array_unshift($names, $form->getName());
            }
            $errors[implode('.', $names)][] = $error->getMessage();
        }

        return $errors;
    }
}
